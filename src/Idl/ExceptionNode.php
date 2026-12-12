<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Idl;

final class ExceptionNode
{
    /**
     * @param  list<FieldNode>  $fields
     */
    public function __construct(
        public readonly string $name,
        public readonly array $fields = [],
    ) {
    }
}
