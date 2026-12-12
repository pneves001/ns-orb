<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Security;

use NevesSoftware\Orb\Exceptions\SystemException;
use NevesSoftware\Orb\Wire\GiopMessage;
use NevesSoftware\Orb\Wire\Ior;

/**
 * Enforces ORB transport, SSRF, reply-channel, and GIOP HMAC authentication policies.
 */
final class SecurityPolicy
{
    /**
     * @param  list<string>  $allowedHosts  Explicitly trusted host:port or host entries
     */
    public function __construct(
        public readonly bool $requireTls = false,
        public readonly bool $allowArbitraryIorHosts = false,
        public readonly array $allowedHosts = [],
        public readonly bool $requireHmacAuth = false,
        public readonly string $hmacSecret = '',
        public readonly int $replayWindowSeconds = 300,
        public readonly int $maxPayloadBytes = 1_048_576,
    ) {
    }

    public function assertValidIorEndpoint(Ior $ior, string $localHost, int $localPort): void
    {
        $profile = $ior->primaryProfile();
        if ($profile === null) {
            return;
        }

        $scheme = strtolower((string) ($profile['scheme'] ?? 'http'));
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new SystemException(SystemException::INV_OBJREF, "Unsupported IOR scheme [{$scheme}].");
        }

        if ($this->requireTls && $scheme !== 'https') {
            throw new SystemException(SystemException::INV_OBJREF, 'Cleartext IOR scheme [http] rejected by TLS policy.');
        }

        $host = (string) ($profile['host'] ?? '');
        $port = (int) ($profile['port'] ?? 8080);

        if ($host === '' || $port < 1 || $port > 65535) {
            throw new SystemException(SystemException::INV_OBJREF, 'Malformed host or port in IOR profile.');
        }

        if ($host === $localHost && $port === $localPort) {
            return;
        }

        if ($this->allowArbitraryIorHosts) {
            return;
        }

        $hostPort = "{$host}:{$port}";
        if (! in_array($host, $this->allowedHosts, true) && ! in_array($hostPort, $this->allowedHosts, true)) {
            throw new SystemException(
                SystemException::INV_OBJREF,
                "IOR target [{$hostPort}] is not in the trusted ORB peer/host allowlist."
            );
        }
    }

    public function assertValidReplyChannel(string $replyChannel): void
    {
        if ($replyChannel === '') {
            return;
        }

        if (preg_match('/^(?:private-)?[A-Za-z0-9_-]+\.reply\.[A-Za-z0-9._-]+$/', $replyChannel) !== 1) {
            throw new SystemException(
                SystemException::BAD_PARAM,
                "Rejected unsafe or malformed GIOP reply_channel [{$replyChannel}]."
            );
        }
    }

    public function signMessage(GiopMessage $message): GiopMessage
    {
        if ($this->hmacSecret === '') {
            return $message;
        }

        $ts = (string) time();
        $contexts = $message->serviceContexts;
        $contexts['orb_ts'] = $ts;
        $contexts['orb_sig'] = $this->computeSignature($message, $ts);

        return new GiopMessage(
            type: $message->type,
            requestId: $message->requestId,
            sourceOrbId: $message->sourceOrbId,
            replyChannel: $message->replyChannel,
            objectKey: $message->objectKey,
            operation: $message->operation,
            payload: $message->payload,
            serviceContexts: $contexts,
            replyStatus: $message->replyStatus,
            locateStatus: $message->locateStatus,
            oneway: $message->oneway,
        );
    }

    public function verifyMessage(GiopMessage $message): void
    {
        if (! $this->requireHmacAuth) {
            return;
        }

        if ($this->hmacSecret === '') {
            throw new SystemException(SystemException::INTERNAL, 'HMAC auth required but no hmac_secret is configured.');
        }

        $ts = (string) ($message->serviceContexts['orb_ts'] ?? '');
        $sig = (string) ($message->serviceContexts['orb_sig'] ?? '');
        if ($ts === '' || $sig === '' || ! ctype_digit($ts)) {
            throw new SystemException(SystemException::BAD_PARAM, 'Missing GIOP authentication signature or timestamp.');
        }

        $age = abs(time() - (int) $ts);
        if ($age > $this->replayWindowSeconds) {
            throw new SystemException(SystemException::BAD_PARAM, 'Expired GIOP authentication timestamp.');
        }

        $expected = $this->computeSignature($message, $ts);
        if (! hash_equals($expected, $sig)) {
            throw new SystemException(SystemException::BAD_PARAM, 'Invalid GIOP authentication signature.');
        }
    }

    private function computeSignature(GiopMessage $message, string $timestamp): string
    {
        $canonical = json_encode([
            'type' => $message->type->value,
            'request_id' => $message->requestId,
            'source_orb_id' => $message->sourceOrbId,
            'reply_channel' => $message->replyChannel,
            'object_key' => $message->objectKey,
            'operation' => $message->operation,
            'payload' => $message->payload,
            'ts' => $timestamp,
        ], JSON_THROW_ON_ERROR);

        return hash_hmac('sha256', $canonical, $this->hmacSecret);
    }
}
