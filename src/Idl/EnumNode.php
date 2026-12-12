<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Idl;

final class EnumNode
{
    /**
     * @param  list<string>  $cases
     */
    public function __construct(
        public readonly string $name,
        public readonly array $cases = [],
    ) {
    }
}
