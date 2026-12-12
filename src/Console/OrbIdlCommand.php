<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Console;

use Illuminate\Console\Command;
use NevesSoftware\Orb\Idl\IdlCompiler;
use NevesSoftware\Orb\Idl\ModuleNode;

final class OrbIdlCommand extends Command
{
    protected $signature = 'orb:idl
        {action=compile : Action: compile, validate, make, inspect}
        {target? : Path to the .idl file (or IDL name when action=make)}
        {--lang=all : Target language(s): all, php, rust, go, dart, inertia, typescript (ts), javascript (js), vue}
        {--out= : Override output base directory}
        {--namespace= : Override PHP namespace}
        {--go-package= : Override Go package name}';

    protected $description = 'CORBA IDL tool for validating, inspecting, scaffolding, and compiling IDL to PHP, Rust, Go, and Dart (Daravel)';

    public function handle(IdlCompiler $compiler): int
    {
        $action = (string) $this->argument('action');
        $target = (string) ($this->argument('target') ?? '');

        return match ($action) {
            'compile' => $this->handleCompile($compiler, $target),
            'validate' => $this->handleValidate($compiler, $target),
            'inspect' => $this->handleInspect($compiler, $target),
            'make' => $this->handleMake($target),
            default => $this->unknownAction($action),
        };
    }

    private function handleCompile(IdlCompiler $compiler, string $target): int
    {
        $idlPath = $this->resolveIdlPath($target);
        if (! is_file($idlPath)) {
            $this->error("IDL file not found: {$idlPath}");

            return self::FAILURE;
        }

        $lang = strtolower((string) $this->option('lang'));
        $configuredOut = (array) config('orb.idl.output', []);
        $overrideOut = $this->option('out');

        $outputDirs = [
            'php' => $overrideOut ? rtrim((string) $overrideOut, '/') . '/php' : ($configuredOut['php'] ?? app_path('Orb/Generated')),
            'rust' => $overrideOut ? rtrim((string) $overrideOut, '/') . '/rust' : ($configuredOut['rust'] ?? base_path('orb-generated/rust')),
            'go' => $overrideOut ? rtrim((string) $overrideOut, '/') . '/go' : ($configuredOut['go'] ?? base_path('orb-generated/go')),
            'dart' => $overrideOut ? rtrim((string) $overrideOut, '/') . '/dart' : ($configuredOut['dart'] ?? base_path('orb-generated/dart')),
            'inertia' => $overrideOut ? rtrim((string) $overrideOut, '/') . '/inertia' : ($configuredOut['inertia'] ?? resource_path('js/orb-generated')),
            'typescript' => $overrideOut ? rtrim((string) $overrideOut, '/') . '/typescript' : ($configuredOut['typescript'] ?? base_path('orb-generated/ts')),
            'javascript' => $overrideOut ? rtrim((string) $overrideOut, '/') . '/javascript' : ($configuredOut['javascript'] ?? base_path('orb-generated/js')),
            'vue' => $overrideOut ? rtrim((string) $overrideOut, '/') . '/vue' : ($configuredOut['vue'] ?? resource_path('js/orb-vue')),
        ];

        $written = $compiler->compileToDisk($idlPath, $lang, $outputDirs, [
            'php_namespace' => $this->option('namespace') ?: config('orb.idl.php_namespace', 'App\\Orb\\Generated'),
            'go_package' => $this->option('go-package') ?: config('orb.idl.go_package', 'orbgen'),
        ]);

        foreach ($written as $file) {
            $this->line("  Generated: {$file}");
        }
        $this->info('Compiled ' . count($written) . ' file(s) from [' . basename($idlPath) . "].");

        return self::SUCCESS;
    }

    private function handleValidate(IdlCompiler $compiler, string $target): int
    {
        $idlPath = $this->resolveIdlPath($target);
        $doc = $compiler->parseFile($idlPath);
        $this->info("IDL [{$idlPath}] is valid (" . count($doc->modules) . ' top-level module(s), ' . count($doc->interfaces) . ' top-level interface(s)).');

        return self::SUCCESS;
    }

    private function handleInspect(IdlCompiler $compiler, string $target): int
    {
        $idlPath = $this->resolveIdlPath($target);
        $doc = $compiler->parseFile($idlPath);

        $rows = [];
        $walk = function (array $modules, string $prefix) use (&$walk, &$rows): void {
            /** @var ModuleNode $mod */
            foreach ($modules as $mod) {
                $scope = $prefix === '' ? $mod->name : "{$prefix}::{$mod->name}";
                foreach ($mod->interfaces as $iface) {
                    $ops = implode(', ', array_map(static fn ($op): string => $op->name, $iface->operations));
                    $rows[] = [$scope, $iface->name, $ops];
                }
                $walk($mod->modules, $scope);
            }
        };

        foreach ($doc->interfaces as $iface) {
            $ops = implode(', ', array_map(static fn ($op): string => $op->name, $iface->operations));
            $rows[] = ['<root>', $iface->name, $ops];
        }
        $walk($doc->modules, '');

        $this->table(['Module', 'Interface', 'Operations'], $rows);

        return self::SUCCESS;
    }

    private function handleMake(string $name): int
    {
        if ($name === '') {
            $this->error('Please provide an IDL name, e.g. `php artisan orb:idl make Billing`.');

            return self::FAILURE;
        }

        $cleanName = preg_replace('/\.idl$/i', '', $name) ?? $name;
        $slug = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $cleanName) ?? $cleanName);
        $pascal = str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $cleanName)));

        $dir = (string) config('orb.idl.source_dir', base_path('idl'));
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $path = "{$dir}/{$slug}.idl";
        $template = <<<IDL
module {$pascal} {
    struct RequestPayload {
        string id;
        string message;
    };

    struct ResponsePayload {
        boolean ok;
        string detail;
    };

    exception ServiceError {
        long code;
        string reason;
    };

    interface {$pascal}Service {
        ResponsePayload execute(in RequestPayload request) raises (ServiceError);
        oneway void notify(in string eventName);
    };
};

IDL;

        file_put_contents($path, $template);
        $this->info("Created IDL template: {$path}");

        return self::SUCCESS;
    }

    private function resolveIdlPath(string $target): string
    {
        if ($target === '') {
            return (string) config('orb.idl.source_dir', base_path('idl')) . '/echo_greeter.idl';
        }
        if (is_file($target)) {
            return $target;
        }

        return rtrim((string) config('orb.idl.source_dir', base_path('idl')), '/') . '/' . ltrim($target, '/');
    }

    private function unknownAction(string $action): int
    {
        $this->error("Unknown IDL action [{$action}]. Expected: compile, validate, inspect, make.");

        return self::FAILURE;
    }
}
