<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Naming;

use NevesSoftware\Orb\Contracts\NamingStoreInterface;

final class JsonFileNamingStore implements NamingStoreInterface
{
    public function __construct(
        private readonly string $filePath,
    ) {
        $dir = dirname($this->filePath);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
    }

    public function put(string $namePath, array $record): void
    {
        $data = $this->read();
        $data[$namePath] = $record;
        $this->write($data);
    }

    public function get(string $namePath): ?array
    {
        $data = $this->read();

        return $data[$namePath] ?? null;
    }

    public function forget(string $namePath): bool
    {
        $data = $this->read();
        if (! isset($data[$namePath])) {
            return false;
        }
        unset($data[$namePath]);
        $this->write($data);

        return true;
    }

    public function has(string $namePath): bool
    {
        $data = $this->read();

        return isset($data[$namePath]);
    }

    public function listPrefix(string $prefix = ''): array
    {
        $data = $this->read();
        $normalized = trim($prefix, '/');
        if ($normalized === '') {
            return $data;
        }

        $needle = $normalized . '/';

        return array_filter(
            $data,
            static fn (string $key): bool => $key === $normalized || str_starts_with($key, $needle),
            ARRAY_FILTER_USE_KEY
        );
    }

    public function all(): array
    {
        return $this->read();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function read(): array
    {
        if (! is_file($this->filePath)) {
            return [];
        }

        $content = file_get_contents($this->filePath);
        if ($content === false || trim($content) === '') {
            return [];
        }

        $decoded = json_decode($content, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, array<string, mixed>>  $data
     */
    private function write(array $data): void
    {
        file_put_contents(
            $this->filePath,
            json_encode($data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
            LOCK_EX
        );
    }
}
