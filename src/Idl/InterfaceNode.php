<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Idl;

final class InterfaceNode
{
    /**
     * @param  list<string>  $inherits
     * @param  list<OperationNode>  $operations
     * @param  list<AttributeNode>  $attributes
     */
    public function __construct(
        public readonly string $name,
        public readonly array $inherits = [],
        public readonly array $operations = [],
        public readonly array $attributes = [],
    ) {
    }
}
