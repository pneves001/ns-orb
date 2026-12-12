<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Wire;

use JsonException;
use NevesSoftware\Orb\Exceptions\SystemException;

/**
 * Interoperable Object Reference (IOR) and corbaloc:reverb:// URI representation.
 */
final class Ior
{
    public const PREFIX = 'NSIOR:';

    /**
     * @param  array<int, array<string, mixed>>  $profiles
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public readonly string $typeId,
        public readonly string $orbId,
        public readonly string $objectKey,
        public readonly string $channel,
        public readonly array $profiles = [],
        public readonly array $metadata = [],
    ) {
    }

    public function toString(): string
    {
        try {
            $json = json_encode([
                'v' => 1,
                'type_id' => $this->typeId,
                'orb_id' => $this->orbId,
                'object_key' => $this->objectKey,
                'channel' => $this->channel,
                'profiles' => $this->profiles,
                'metadata' => $this->metadata,
            ], JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new SystemException(SystemException::MARSHAL, 'Unable to serialize IOR: ' . $e->getMessage());
        }

        return self::PREFIX . rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    public function toCorbaloc(): string
    {
        $profile = $this->profiles[0] ?? [];
        $scheme = ($profile['scheme'] ?? 'http') === 'https' ? 'reverbs' : 'reverb';
        $host = (string) ($profile['host'] ?? '127.0.0.1');
        $port = (int) ($profile['port'] ?? 8080);
        $appKey = (string) ($profile['app_key'] ?? '');
        $authority = $appKey !== '' ? "{$appKey}@{$host}:{$port}" : "{$host}:{$port}";

        return "corbaloc:{$scheme}://{$authority}/{$this->orbId}/{$this->objectKey}";
    }

    public static function parse(string $reference): self
    {
        if (str_starts_with($reference, self::PREFIX)) {
            $encoded = substr($reference, strlen(self::PREFIX));
            $padded = str_pad(strtr($encoded, '-_', '+/'), strlen($encoded) + (4 - strlen($encoded) % 4) % 4, '=');
            $decoded = base64_decode($padded, true);
            if ($decoded === false) {
                throw new SystemException(SystemException::INV_OBJREF, 'Invalid NSIOR base64 payload.');
            }

            try {
                /** @var array<string, mixed> $data */
                $data = json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw new SystemException(SystemException::INV_OBJREF, 'Invalid NSIOR JSON payload: ' . $e->getMessage());
            }

            return new self(
                typeId: (string) ($data['type_id'] ?? 'IDL:omg.org/CORBA/Object:1.0'),
                orbId: (string) ($data['orb_id'] ?? ''),
                objectKey: (string) ($data['object_key'] ?? ''),
                channel: (string) ($data['channel'] ?? ''),
                profiles: is_array($data['profiles'] ?? null) ? $data['profiles'] : [],
                metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
            );
        }

        if (str_starts_with($reference, 'corbaloc:reverb://') || str_starts_with($reference, 'corbaloc:reverbs://')) {
            return self::parseCorbaloc($reference);
        }

        throw new SystemException(SystemException::INV_OBJREF, "Unrecognized object reference format: {$reference}");
    }

    private static function parseCorbaloc(string $uri): self
    {
        $isTls = str_starts_with($uri, 'corbaloc:reverbs://');
        $trimmed = substr($uri, $isTls ? strlen('corbaloc:reverbs://') : strlen('corbaloc:reverb://'));
        $parts = explode('/', $trimmed, 3);
        if (count($parts) < 3) {
            throw new SystemException(SystemException::INV_OBJREF, "Malformed corbaloc URI: {$uri}");
        }

        [$authority, $orbId, $objectKey] = $parts;
        $appKey = '';
        $hostPort = $authority;
        if (str_contains($authority, '@')) {
            [$appKey, $hostPort] = explode('@', $authority, 2);
        }

        $host = $hostPort;
        $port = $isTls ? 443 : 8080;
        if (str_contains($hostPort, ':')) {
            [$host, $portStr] = explode(':', $hostPort, 2);
            $port = (int) $portStr;
        }

        $channel = "orb.node.{$orbId}";

        return new self(
            typeId: 'IDL:omg.org/CORBA/Object:1.0',
            orbId: $orbId,
            objectKey: $objectKey,
            channel: $channel,
            profiles: [[
                'transport' => 'reverb',
                'scheme' => $isTls ? 'https' : 'http',
                'host' => $host,
                'port' => $port,
                'app_key' => $appKey,
            ]],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function primaryProfile(): ?array
    {
        return $this->profiles[0] ?? null;
    }
}
