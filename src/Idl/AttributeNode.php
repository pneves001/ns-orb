<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Idl;

final class AttributeNode
{
    public function __construct(
        public readonly string $name,
        public readonly TypeRef $type,
        public readonly bool $readonly = false,
    ) {
    }
}
