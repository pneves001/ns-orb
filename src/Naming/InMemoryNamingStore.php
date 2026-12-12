<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Naming;

use NevesSoftware\Orb\Contracts\NamingStoreInterface;

final class InMemoryNamingStore implements NamingStoreInterface
{
    /** @var array<string, array<string, mixed>> */
    private array $bindings = [];

    public function put(string $namePath, array $record): void
    {
        $this->bindings[$namePath] = $record;
    }

    public function get(string $namePath): ?array
    {
        return $this->bindings[$namePath] ?? null;
    }

    public function forget(string $namePath): bool
    {
        if (! isset($this->bindings[$namePath])) {
            return false;
        }
        unset($this->bindings[$namePath]);

        return true;
    }

    public function has(string $namePath): bool
    {
        return isset($this->bindings[$namePath]);
    }

    public function listPrefix(string $prefix = ''): array
    {
        $normalized = trim($prefix, '/');
        if ($normalized === '') {
            return $this->bindings;
        }

        $needle = $normalized . '/';

        return array_filter(
            $this->bindings,
            static fn (string $key): bool => $key === $normalized || str_starts_with($key, $needle),
            ARRAY_FILTER_USE_KEY
        );
    }

    public function all(): array
    {
        return $this->bindings;
    }
}
