<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\InterOrb;

use NevesSoftware\Orb\Exceptions\SystemException;

final class PeerRegistry
{
    /** @var array<string, array<string, mixed>> */
    private array $peers = [];

    /**
     * @param  array<string, array<string, mixed>>  $peers
     */
    public function __construct(array $peers = [])
    {
        foreach ($peers as $alias => $config) {
            $this->register((string) $alias, $config);
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function register(string $alias, array $config): void
    {
        $this->peers[$alias] = [
            'alias' => $alias,
            'orb_id' => (string) ($config['orb_id'] ?? $alias),
            'scheme' => (string) ($config['scheme'] ?? 'http'),
            'host' => (string) ($config['host'] ?? '127.0.0.1'),
            'port' => (int) ($config['port'] ?? 8080),
            'app_id' => (string) ($config['app_id'] ?? 'ns-orb'),
            'app_key' => (string) ($config['app_key'] ?? 'ns-orb-key'),
            'app_secret' => (string) ($config['app_secret'] ?? 'ns-orb-secret'),
            'naming_prefix' => (string) ($config['naming_prefix'] ?? ''),
            'channel_prefix' => (string) ($config['channel_prefix'] ?? 'orb'),
        ];
    }

    public function remove(string $alias): void
    {
        unset($this->peers[$alias]);
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $alias): array
    {
        if (! isset($this->peers[$alias])) {
            throw new SystemException(SystemException::INV_OBJREF, "Unknown Inter-ORB peer [{$alias}].");
        }

        return $this->peers[$alias];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        return $this->peers;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByOrbId(string $orbId): ?array
    {
        foreach ($this->peers as $peer) {
            if ($peer['orb_id'] === $orbId) {
                return $peer;
            }
        }

        return null;
    }
}
