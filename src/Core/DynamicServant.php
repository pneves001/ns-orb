<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Core;

use Closure;
use NevesSoftware\Orb\Contracts\ServantInterface;
use NevesSoftware\Orb\Exceptions\SystemException;

/**
 * Lightweight servant backed by an associative map of operation handlers or an object's public methods.
 */
final class DynamicServant implements ServantInterface
{
    /**
     * @param  array<string, Closure>  $operations
     */
    public function __construct(
        private readonly string $interfaceId,
        private readonly array $operations = [],
        private readonly ?object $target = null,
    ) {
    }

    public function interfaceId(): string
    {
        return $this->interfaceId;
    }

    public function dispatch(string $operation, array $arguments = [], array $context = []): mixed
    {
        if (isset($this->operations[$operation])) {
            return ($this->operations[$operation])(...array_values($arguments));
        }

        if ($this->target !== null && method_exists($this->target, $operation)) {
            return $this->target->{$operation}(...array_values($arguments));
        }

        throw new SystemException(
            SystemException::BAD_OPERATION,
            "Operation [{$operation}] not implemented on [{$this->interfaceId}]."
        );
    }
}
