<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Idl;

final class FieldNode
{
    public function __construct(
        public readonly string $name,
        public readonly TypeRef $type,
    ) {
    }
}
