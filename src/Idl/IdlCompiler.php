<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Idl;

use NevesSoftware\Orb\Exceptions\OrbException;
use NevesSoftware\Orb\Idl\Generators\DartDaravelGenerator;
use NevesSoftware\Orb\Idl\Generators\GeneratorInterface;
use NevesSoftware\Orb\Idl\Generators\GoLaravelGenerator;
use NevesSoftware\Orb\Idl\Generators\InertiaTypeScriptGenerator;
use NevesSoftware\Orb\Idl\Generators\JavaScriptGenerator;
use NevesSoftware\Orb\Idl\Generators\PhpLaravelGenerator;
use NevesSoftware\Orb\Idl\Generators\RustLaravelGenerator;
use NevesSoftware\Orb\Idl\Generators\TypeScriptGenerator;
use NevesSoftware\Orb\Idl\Generators\VueGenerator;

final class IdlCompiler
{
    /** @var array<string, GeneratorInterface> */
    private array $generators = [];

    public function __construct()
    {
        $this->registerGenerator(new PhpLaravelGenerator());
        $this->registerGenerator(new RustLaravelGenerator());
        $this->registerGenerator(new GoLaravelGenerator());
        $this->registerGenerator(new DartDaravelGenerator());
        $this->registerGenerator(new InertiaTypeScriptGenerator());
        $this->registerGenerator(new TypeScriptGenerator());
        $this->registerGenerator(new JavaScriptGenerator());
        $this->registerGenerator(new VueGenerator());
    }

    public function registerGenerator(GeneratorInterface $generator): void
    {
        $this->generators[$generator->target()] = $generator;
    }

    public function parseFile(string $idlPath): IdlDocument
    {
        if (! is_file($idlPath)) {
            throw new OrbException("IDL file not found: {$idlPath}");
        }

        $source = file_get_contents($idlPath);
        if ($source === false) {
            throw new OrbException("Unable to read IDL file: {$idlPath}");
        }

        return (new Parser())->parse($source);
    }

    /**
     * Compile an IDL file for one or more targets ('php', 'rust', 'go', 'dart', or 'all').
     *
     * @param  array<string, mixed>  $options
     * @return array<string, array<string, string>> Map of target => [relativePath => generatedCode]
     */
    public function compile(string $idlSource, string $target = 'all', array $options = []): array
    {
        $document = (new Parser())->parse($idlSource);
        $normalized = match ($target) {
            'ts' => 'typescript',
            'js' => 'javascript',
            default => $target,
        };
        $targets = $normalized === 'all' ? array_keys($this->generators) : [$normalized];
        $output = [];

        foreach ($targets as $lang) {
            if (! isset($this->generators[$lang])) {
                throw new OrbException("Unsupported IDL target [{$lang}]. Supported: " . implode(', ', array_keys($this->generators)));
            }
            $output[$lang] = $this->generators[$lang]->generate($document, $options);
        }

        return $output;
    }

    /**
     * Compile an IDL file and write generated outputs to target directories.
     *
     * @param  array<string, string>  $outputDirs Map of target => directory path
     * @param  array<string, mixed>  $options
     * @return array<int, string> List of written file paths
     */
    public function compileToDisk(string $idlPath, string $target, array $outputDirs, array $options = []): array
    {
        $source = file_get_contents($idlPath);
        if ($source === false) {
            throw new OrbException("Unable to read IDL file: {$idlPath}");
        }

        $compiled = $this->compile($source, $target, $options);
        $written = [];

        foreach ($compiled as $lang => $files) {
            $baseDir = rtrim($outputDirs[$lang] ?? getcwd() . "/orb-generated/{$lang}", '/');
            foreach ($files as $relPath => $content) {
                $fullPath = "{$baseDir}/{$relPath}";
                $dir = dirname($fullPath);
                if (! is_dir($dir)) {
                    mkdir($dir, 0775, true);
                }
                file_put_contents($fullPath, $content);
                $written[] = $fullPath;
            }
        }

        return $written;
    }
}
