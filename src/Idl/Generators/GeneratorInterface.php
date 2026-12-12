<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Idl\Generators;

use NevesSoftware\Orb\Idl\IdlDocument;

interface GeneratorInterface
{
    public function target(): string;

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, string> Map of relative file path => generated source code
     */
    public function generate(IdlDocument $document, array $options = []): array;
}
