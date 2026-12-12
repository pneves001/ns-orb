<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Naming;

use NevesSoftware\Orb\Contracts\NamingStoreInterface;
use NevesSoftware\Orb\Exceptions\SystemException;

/**
 * Atomic file-backed CosNaming store using exclusive/shared file locking to prevent TOCTOU races.
 */
final class JsonFileNamingStore implements NamingStoreInterface
{
    public function __construct(
        private readonly string $filePath,
        private readonly int $maxEntries = 10000,
    ) {
        $dir = dirname($this->filePath);
        if (! is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
    }

    public function put(string $namePath, array $record): void
    {
        $this->mutate(function (array &$data) use ($namePath, $record): void {
            if (! isset($data[$namePath]) && count($data) >= $this->maxEntries) {
                throw new SystemException(SystemException::INTERNAL, 'Naming store capacity limit reached.');
            }
            $data[$namePath] = $record;
        });
    }

    public function get(string $namePath): ?array
    {
        $data = $this->readLocked();

        return $data[$namePath] ?? null;
    }

    public function forget(string $namePath): bool
    {
        $removed = false;
        $this->mutate(static function (array &$data) use ($namePath, &$removed): void {
            if (isset($data[$namePath])) {
                unset($data[$namePath]);
                $removed = true;
            }
        });

        return $removed;
    }

    public function has(string $namePath): bool
    {
        $data = $this->readLocked();

        return isset($data[$namePath]);
    }

    public function listPrefix(string $prefix = ''): array
    {
        $data = $this->readLocked();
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
        return $this->readLocked();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function readLocked(): array
    {
        if (! is_file($this->filePath)) {
            return [];
        }

        $fp = fopen($this->filePath, 'rb');
        if ($fp === false) {
            return [];
        }

        try {
            flock($fp, LOCK_SH);
            $content = stream_get_contents($fp);
            if ($content === false || trim($content) === '') {
                return [];
            }
            $decoded = json_decode($content, true);

            return is_array($decoded) ? $decoded : [];
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /**
     * @param  callable(array<string, array<string, mixed>>&): void  $mutator
     */
    private function mutate(callable $mutator): void
    {
        $fp = fopen($this->filePath, 'c+b');
        if ($fp === false) {
            throw new SystemException(SystemException::INTERNAL, "Unable to open naming store [{$this->filePath}].");
        }

        try {
            flock($fp, LOCK_EX);
            $content = stream_get_contents($fp);
            $data = ($content !== false && trim($content) !== '') ? json_decode($content, true) : [];
            if (! is_array($data)) {
                $data = [];
            }

            $mutator($data);

            $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, $encoded);
            fflush($fp);
            @chmod($this->filePath, 0640);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }
}
