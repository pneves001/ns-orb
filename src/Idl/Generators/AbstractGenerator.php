<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Idl\Generators;

use NevesSoftware\Orb\Idl\IdlDocument;
use NevesSoftware\Orb\Idl\ModuleNode;

abstract class AbstractGenerator implements GeneratorInterface
{
    /**
     * Flatten nested modules into a list of [modulePathSegments, containerNode].
     *
     * @return list<array{path: list<string>, node: IdlDocument|ModuleNode}>
     */
    protected function flattenScopes(IdlDocument $document): array
    {
        $scopes = [];
        if (
            $document->interfaces !== [] ||
            $document->structs !== [] ||
            $document->enums !== [] ||
            $document->exceptions !== [] ||
            $document->typedefs !== [] ||
            $document->consts !== []
        ) {
            $scopes[] = ['path' => [], 'node' => $document];
        }

        foreach ($document->modules as $module) {
            $this->collectModuleScopes($module, [$module->name], $scopes);
        }

        return $scopes;
    }

    /**
     * @param  list<string>  $path
     * @param  list<array{path: list<string>, node: IdlDocument|ModuleNode}>  $scopes
     */
    private function collectModuleScopes(ModuleNode $module, array $path, array &$scopes): void
    {
        if (
            $module->interfaces !== [] ||
            $module->structs !== [] ||
            $module->enums !== [] ||
            $module->exceptions !== [] ||
            $module->typedefs !== [] ||
            $module->consts !== []
        ) {
            $scopes[] = ['path' => $path, 'node' => $module];
        }

        foreach ($module->modules as $child) {
            $next = $path;
            $next[] = $child->name;
            $this->collectModuleScopes($child, $next, $scopes);
        }
    }

    protected function toSnakeCase(string $value): string
    {
        $snake = preg_replace('/(?<!^)[A-Z]/', '_$0', $value) ?? $value;

        return strtolower(str_replace('-', '_', $snake));
    }

    protected function toPascalCase(string $value): string
    {
        return str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $value)));
    }
}
