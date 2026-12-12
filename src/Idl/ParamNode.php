<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Idl;

final class ParamNode
{
    public function __construct(
        public readonly string $direction,
        public readonly TypeRef $type,
        public readonly string $name,
    ) {
    }
}
