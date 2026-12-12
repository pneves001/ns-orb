<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Transport;

use JsonException;
use NevesSoftware\Orb\Wire\GiopMessage;

final class PusherProtocolCodec
{
    public const EVENT_GIOP = 'giop.message';
    public const CLIENT_EVENT_GIOP = 'client-giop';

    public function __construct(
        private readonly string $appId,
        private readonly string $appKey,
        private readonly string $appSecret,
    ) {
    }

    public function websocketUrl(string $scheme, string $host, int $port): string
    {
        $wsScheme = $scheme === 'https' ? 'wss' : 'ws';

        return "{$wsScheme}://{$host}:{$port}/app/{$this->appKey}?protocol=7&client=ns-orb&version=1.0";
    }

    public function signChannelAuth(string $socketId, string $channel): string
    {
        $signature = hash_hmac('sha256', "{$socketId}:{$channel}", $this->appSecret);

        return "{$this->appKey}:{$signature}";
    }

    public function encodeSubscribe(string $channel, ?string $socketId = null): string
    {
        $data = ['channel' => $channel];
        if (str_starts_with($channel, 'private-') || str_starts_with($channel, 'presence-')) {
            if ($socketId === null || $socketId === '') {
                throw new \InvalidArgumentException("Socket ID is required to authorize private channel [{$channel}].");
            }
            $data['auth'] = $this->signChannelAuth($socketId, $channel);
        }

        return json_encode([
            'event' => 'pusher:subscribe',
            'data' => $data,
        ], JSON_THROW_ON_ERROR);
    }

    public function encodeClientGiop(string $channel, GiopMessage $message): string
    {
        return json_encode([
            'event' => self::CLIENT_EVENT_GIOP,
            'channel' => $channel,
            'data' => $message->toArray(),
        ], JSON_THROW_ON_ERROR);
    }

    public function encodePong(): string
    {
        return json_encode(['event' => 'pusher:pong', 'data' => new \stdClass()], JSON_THROW_ON_ERROR);
    }

    /**
     * Build signed HTTP POST URL + JSON body for Laravel Reverb's Pusher REST API.
     *
     * @return array{url: string, body: string}
     */
    public function buildHttpTriggerRequest(string $scheme, string $host, int $port, string $channel, GiopMessage $message): array
    {
        $path = "/apps/{$this->appId}/events";
        $body = json_encode([
            'name' => self::EVENT_GIOP,
            'channels' => [$channel],
            'data' => $message->toJson(),
        ], JSON_THROW_ON_ERROR);

        $queryParams = [
            'auth_key' => $this->appKey,
            'auth_timestamp' => (string) time(),
            'auth_version' => '1.0',
            'body_md5' => md5($body),
        ];
        ksort($queryParams);
        $queryString = http_build_query($queryParams, '', '&', PHP_QUERY_RFC3986);
        $stringToSign = "POST\n{$path}\n{$queryString}";
        $signature = hash_hmac('sha256', $stringToSign, $this->appSecret);

        $httpScheme = strtolower($scheme);
        if (! in_array($httpScheme, ['http', 'https'], true)) {
            throw new \InvalidArgumentException("Unsupported Reverb HTTP scheme [{$scheme}].");
        }
        $url = "{$httpScheme}://{$host}:{$port}{$path}?{$queryString}&auth_signature={$signature}";

        return [
            'url' => $url,
            'body' => $body,
        ];
    }

    /**
     * Decode an incoming Pusher WebSocket frame.
     *
     * @return array{event: string, channel: ?string, data: mixed}
     */
    public function decodeFrame(string $rawFrame): array
    {
        try {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($rawFrame, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return ['event' => 'invalid', 'channel' => null, 'data' => ['error' => $e->getMessage()]];
        }

        $data = $decoded['data'] ?? null;
        if (is_string($data) && $data !== '') {
            try {
                $data = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                // Keep raw string if not JSON
            }
        }

        return [
            'event' => (string) ($decoded['event'] ?? ''),
            'channel' => isset($decoded['channel']) ? (string) $decoded['channel'] : null,
            'data' => $data,
        ];
    }
}
