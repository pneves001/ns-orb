<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Idl;

final class ConstNode
{
    public function __construct(
        public readonly string $name,
        public readonly TypeRef $type,
        public readonly string $value,
    ) {
    }
}
