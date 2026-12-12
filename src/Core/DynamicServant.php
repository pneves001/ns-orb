<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Core;

use Closure;
use NevesSoftware\Orb\Contracts\ServantInterface;
use NevesSoftware\Orb\Exceptions\SystemException;
use ReflectionMethod;

/**
 * Lightweight servant backed by an associative map of operation handlers or an allowlisted object's public methods.
 */
final class DynamicServant implements ServantInterface
{
    /**
     * @param  array<string, Closure>  $operations
     * @param  list<string>|null  $allowedOperations
     */
    public function __construct(
        private readonly string $interfaceId,
        private readonly array $operations = [],
        private readonly ?object $target = null,
        private readonly ?array $allowedOperations = null,
    ) {
    }

    public function interfaceId(): string
    {
        return $this->interfaceId;
    }

    public function dispatch(string $operation, array $arguments = [], array $context = []): mixed
    {
        if (str_starts_with($operation, '__')) {
            throw new SystemException(
                SystemException::BAD_OPERATION,
                "Magic method [{$operation}] cannot be invoked remotely."
            );
        }

        if ($this->allowedOperations !== null && ! in_array($operation, $this->allowedOperations, true)) {
            throw new SystemException(
                SystemException::BAD_OPERATION,
                "Operation [{$operation}] is not in the servant allowlist for [{$this->interfaceId}]."
            );
        }

        if (isset($this->operations[$operation])) {
            return ($this->operations[$operation])(...array_values($arguments));
        }

        if ($this->target !== null && method_exists($this->target, $operation)) {
            $ref = new ReflectionMethod($this->target, $operation);
            if ($ref->isPublic() && ! $ref->isConstructor() && ! $ref->isDestructor()) {
                return $this->target->{$operation}(...array_values($arguments));
            }
        }

        throw new SystemException(
            SystemException::BAD_OPERATION,
            "Operation [{$operation}] not implemented on [{$this->interfaceId}]."
        );
    }
}
