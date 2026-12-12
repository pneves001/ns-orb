<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Naming;

use NevesSoftware\Orb\Contracts\ServantInterface;
use NevesSoftware\Orb\Exceptions\SystemException;

final class NamingServant implements ServantInterface
{
    public function __construct(
        private readonly NamingService $service,
    ) {
    }

    public function interfaceId(): string
    {
        return 'IDL:omg.org/CosNaming/NamingContext:1.0';
    }

    public function service(): NamingService
    {
        return $this->service;
    }

    public function dispatch(string $operation, array $arguments = [], array $context = []): mixed
    {
        $args = array_values($arguments);

        return match ($operation) {
            'bind' => $this->handleBind($args),
            'rebind' => $this->handleRebind($args),
            'unbind' => $this->handleUnbind($args),
            'resolve' => $this->service->resolve((string) ($args[0] ?? '')),
            'bindNewContext' => $this->handleBindNewContext($args),
            'list' => $this->service->list((string) ($args[0] ?? '')),
            default => throw new SystemException(
                SystemException::BAD_OPERATION,
                "Unknown CosNaming operation [{$operation}]."
            ),
        };
    }

    /**
     * @param  array<int, mixed>  $args
     */
    private function handleBind(array $args): bool
    {
        $this->service->bind((string) ($args[0] ?? ''), (string) ($args[1] ?? ''), (string) ($args[2] ?? 'object'));

        return true;
    }

    /**
     * @param  array<int, mixed>  $args
     */
    private function handleRebind(array $args): bool
    {
        $this->service->rebind((string) ($args[0] ?? ''), (string) ($args[1] ?? ''), (string) ($args[2] ?? 'object'));

        return true;
    }

    /**
     * @param  array<int, mixed>  $args
     */
    private function handleUnbind(array $args): bool
    {
        $this->service->unbind((string) ($args[0] ?? ''));

        return true;
    }

    /**
     * @param  array<int, mixed>  $args
     */
    private function handleBindNewContext(array $args): bool
    {
        $this->service->bindNewContext((string) ($args[0] ?? ''));

        return true;
    }
}
