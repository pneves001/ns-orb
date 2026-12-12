<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Naming;

use NevesSoftware\Orb\Contracts\NamingStoreInterface;
use NevesSoftware\Orb\Exceptions\UserException;

/**
 * CORBA CosNaming Service implementation with hierarchical contexts and federation support.
 */
final class NamingService
{
    public const NOT_FOUND = 'IDL:omg.org/CosNaming/NamingContext/NotFound:1.0';
    public const ALREADY_BOUND = 'IDL:omg.org/CosNaming/NamingContext/AlreadyBound:1.0';
    public const INVALID_NAME = 'IDL:omg.org/CosNaming/NamingContext/InvalidName:1.0';

    public function __construct(
        private readonly NamingStoreInterface $store = new InMemoryNamingStore(),
    ) {
    }

    public function bind(string $name, string $ior, string $kind = 'object'): void
    {
        $normalized = $this->normalizeName($name);
        if ($this->store->has($normalized)) {
            throw new UserException(self::ALREADY_BOUND, "Name [{$normalized}] is already bound.", ['name' => $normalized]);
        }

        $this->ensureParentContexts($normalized);
        $this->store->put($normalized, [
            'name' => $normalized,
            'kind' => $kind,
            'type' => 'object',
            'ior' => $ior,
            'updated_at' => time(),
        ]);
    }

    public function rebind(string $name, string $ior, string $kind = 'object'): void
    {
        $normalized = $this->normalizeName($name);
        $this->ensureParentContexts($normalized);
        $this->store->put($normalized, [
            'name' => $normalized,
            'kind' => $kind,
            'type' => 'object',
            'ior' => $ior,
            'updated_at' => time(),
        ]);
    }

    public function bindNewContext(string $contextPath): void
    {
        $normalized = $this->normalizeName($contextPath);
        if ($this->store->has($normalized)) {
            throw new UserException(self::ALREADY_BOUND, "Context [{$normalized}] is already bound.", ['name' => $normalized]);
        }

        $this->ensureParentContexts($normalized);
        $this->store->put($normalized, [
            'name' => $normalized,
            'kind' => 'context',
            'type' => 'context',
            'ior' => null,
            'updated_at' => time(),
        ]);
    }

    public function unbind(string $name): void
    {
        $normalized = $this->normalizeName($name);
        if (! $this->store->forget($normalized)) {
            throw new UserException(self::NOT_FOUND, "Name [{$normalized}] was not found.", ['name' => $normalized]);
        }
    }

    public function resolve(string $name): string
    {
        $normalized = $this->normalizeName($name);
        $record = $this->store->get($normalized);
        if ($record === null || ($record['type'] ?? '') !== 'object' || ! is_string($record['ior'] ?? null)) {
            throw new UserException(self::NOT_FOUND, "Object binding [{$normalized}] not found.", ['name' => $normalized]);
        }

        return $record['ior'];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function list(string $prefix = ''): array
    {
        return $this->store->listPrefix($prefix);
    }

    private function normalizeName(string $name): string
    {
        $trimmed = trim($name, " \t\n\r\0\x0B/");
        if ($trimmed === '' || str_contains($trimmed, '//')) {
            throw new UserException(self::INVALID_NAME, "Invalid CosNaming path: [{$name}].", ['name' => $name]);
        }

        return $trimmed;
    }

    private function ensureParentContexts(string $normalized): void
    {
        $parts = explode('/', $normalized);
        array_pop($parts);
        $accum = '';
        foreach ($parts as $part) {
            $accum = $accum === '' ? $part : "{$accum}/{$part}";
            if (! $this->store->has($accum)) {
                $this->store->put($accum, [
                    'name' => $accum,
                    'kind' => 'context',
                    'type' => 'context',
                    'ior' => null,
                    'updated_at' => time(),
                ]);
            }
        }
    }
}
