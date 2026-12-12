<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Idl;

final class OperationNode
{
    /**
     * @param  list<ParamNode>  $params
     * @param  list<string>  $raises
     */
    public function __construct(
        public readonly string $name,
        public readonly TypeRef $returnType,
        public readonly array $params = [],
        public readonly bool $oneway = false,
        public readonly array $raises = [],
    ) {
    }
}
