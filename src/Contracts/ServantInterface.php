<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Contracts;

use NevesSoftware\Orb\Wire\GiopMessage;

interface ServantInterface
{
    /**
     * CORBA Repository Interface ID, e.g. "IDL:Demo/Greeter:1.0".
     */
    public function interfaceId(): string;

    /**
     * Dispatch an operation on this servant and return the serialized result.
     *
     * @param  array<int|string, mixed>  $arguments
     * @param  array<string, mixed>  $context
     */
    public function dispatch(string $operation, array $arguments = [], array $context = []): mixed;
}
