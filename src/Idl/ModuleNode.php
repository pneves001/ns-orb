<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Idl;

final class ModuleNode
{
    /**
     * @param  list<ModuleNode>  $modules
     * @param  list<InterfaceNode>  $interfaces
     * @param  list<StructNode>  $structs
     * @param  list<EnumNode>  $enums
     * @param  list<ExceptionNode>  $exceptions
     * @param  list<TypedefNode>  $typedefs
     * @param  list<ConstNode>  $consts
     */
    public function __construct(
        public readonly string $name,
        public readonly array $modules = [],
        public readonly array $interfaces = [],
        public readonly array $structs = [],
        public readonly array $enums = [],
        public readonly array $exceptions = [],
        public readonly array $typedefs = [],
        public readonly array $consts = [],
    ) {
    }
}
