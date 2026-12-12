<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Idl;

final class TypeRef
{
    /**
     * @param  list<TypeRef>  $typeArgs
     */
    public function __construct(
        public readonly string $name,
        public readonly array $typeArgs = [],
    ) {
    }

    public function __toString(): string
    {
        if ($this->typeArgs === []) {
            return $this->name;
        }

        return $this->name . '<' . implode(', ', array_map('strval', $this->typeArgs)) . '>';
    }
}
