<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Contracts;

interface NamingStoreInterface
{
    /**
     * @param  array<string, mixed>  $record
     */
    public function put(string $namePath, array $record): void;

    /**
     * @return array<string, mixed>|null
     */
    public function get(string $namePath): ?array;

    public function forget(string $namePath): bool;

    public function has(string $namePath): bool;

    /**
     * @return array<string, array<string, mixed>>
     */
    public function listPrefix(string $prefix = ''): array;

    /**
     * @return array<string, array<string, mixed>>
     */
    public function all(): array;
}
