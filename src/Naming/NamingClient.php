<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Naming;

use NevesSoftware\Orb\Core\ObjectProxy;
use NevesSoftware\Orb\Core\Orb;

final class NamingClient
{
    public function __construct(
        private readonly Orb $orb,
        private readonly ObjectProxy $proxy,
    ) {
    }

    public function bind(string $name, string $ior, string $kind = 'object'): void
    {
        $this->proxy->invoke('bind', [$name, $ior, $kind]);
    }

    public function rebind(string $name, string $ior, string $kind = 'object'): void
    {
        $this->proxy->invoke('rebind', [$name, $ior, $kind]);
    }

    public function unbind(string $name): void
    {
        $this->proxy->invoke('unbind', [$name]);
    }

    public function bindNewContext(string $contextPath): void
    {
        $this->proxy->invoke('bindNewContext', [$contextPath]);
    }

    public function resolveIor(string $name): string
    {
        return (string) $this->proxy->invoke('resolve', [$name]);
    }

    public function resolve(string $name): ObjectProxy
    {
        return $this->orb->stringToObject($this->resolveIor($name));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function list(string $prefix = ''): array
    {
        $result = $this->proxy->invoke('list', [$prefix]);

        return is_array($result) ? $result : [];
    }
}
