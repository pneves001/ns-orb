<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Tests\Unit;

use NevesSoftware\Orb\Idl\IdlCompiler;
use NevesSoftware\Orb\Tests\TestCase;

final class IdlParserAndCompilerTest extends TestCase
{
    public function test_compiles_sample_idl_to_all_four_laravel_ports(): void
    {
        $source = file_get_contents(__DIR__ . '/../../idl/echo_greeter.idl');
        $this->assertNotFalse($source);

        $compiler = new IdlCompiler();
        $out = $compiler->compile($source, 'all');

        $this->assertArrayHasKey('php', $out);
        $this->assertArrayHasKey('rust', $out);
        $this->assertArrayHasKey('go', $out);
        $this->assertArrayHasKey('dart', $out);
        $this->assertArrayHasKey('inertia', $out);
        $this->assertArrayHasKey('typescript', $out);
        $this->assertArrayHasKey('javascript', $out);
        $this->assertArrayHasKey('vue', $out);

        // PHP outputs
        $this->assertArrayHasKey('Demo/GreeterInterface.php', $out['php']);
        $this->assertArrayHasKey('Demo/GreeterStub.php', $out['php']);
        $this->assertArrayHasKey('Demo/GreeterSkeleton.php', $out['php']);
        $this->assertArrayHasKey('Demo/GreetingRequest.php', $out['php']);
        $this->assertArrayHasKey('Demo/Priority.php', $out['php']);
        $this->assertArrayHasKey('Demo/GreetingRejected.php', $out['php']);

        // Rust outputs (laravel/rust-framework)
        $this->assertArrayHasKey('demo.rs', $out['rust']);
        $this->assertArrayHasKey('mod.rs', $out['rust']);
        $this->assertStringContainsString('pub trait Greeter', $out['rust']['demo.rs']);
        $this->assertStringContainsString('GreeterSkeleton', $out['rust']['demo.rs']);

        // Go outputs (go.laravel.com)
        $this->assertArrayHasKey('demo.go', $out['go']);
        $this->assertStringContainsString('type Greeter interface', $out['go']['demo.go']);
        $this->assertStringContainsString('type GreeterSkeleton struct', $out['go']['demo.go']);

        // Dart outputs (Daravel)
        $this->assertArrayHasKey('demo.dart', $out['dart']);
        $this->assertStringContainsString('abstract interface class Greeter', $out['dart']['demo.dart']);
        $this->assertStringContainsString('final class GreeterSkeleton implements Servant', $out['dart']['demo.dart']);

        // Inertia.js outputs (TypeScript)
        $this->assertArrayHasKey('demo.ts', $out['inertia']);
        $this->assertStringContainsString('export interface Greeter', $out['inertia']['demo.ts']);
        $this->assertStringContainsString('export class GreeterStub implements Greeter', $out['inertia']['demo.ts']);

        // Standalone TypeScript outputs (Stub + Skeleton)
        $this->assertArrayHasKey('demo.ts', $out['typescript']);
        $this->assertStringContainsString('export class GreeterStub', $out['typescript']['demo.ts']);
        $this->assertStringContainsString('export class GreeterSkeleton implements Servant', $out['typescript']['demo.ts']);

        // Standalone JavaScript outputs (.js + .d.ts)
        $this->assertArrayHasKey('demo.js', $out['javascript']);
        $this->assertArrayHasKey('demo.d.ts', $out['javascript']);
        $this->assertStringContainsString('export class GreeterStub', $out['javascript']['demo.js']);
        $this->assertStringContainsString('export class GreeterSkeleton', $out['javascript']['demo.js']);
        $this->assertStringContainsString('export declare class GreeterStub', $out['javascript']['demo.d.ts']);

        // Vue 3 Composition API outputs
        $this->assertArrayHasKey('demo.vue.ts', $out['vue']);
        $this->assertStringContainsString('export function useGreeter', $out['vue']['demo.vue.ts']);
        $this->assertStringContainsString("from '@nevessoftware/ns-orb-vue'", $out['vue']['demo.vue.ts']);
    }

    public function test_compiles_av_streams_idl_across_all_targets(): void
    {
        $source = file_get_contents(__DIR__ . '/../../idl/av_streams.idl');
        $this->assertNotFalse($source);

        $out = (new IdlCompiler())->compile($source, 'all');
        $this->assertArrayHasKey('AVStreams/BasicStreamCtrlInterface.php', $out['php']);
        $this->assertArrayHasKey('avstreams.rs', $out['rust']);
        $this->assertArrayHasKey('avstreams.go', $out['go']);
        $this->assertArrayHasKey('avstreams.dart', $out['dart']);
        $this->assertArrayHasKey('avstreams.ts', $out['typescript']);
        $this->assertArrayHasKey('avstreams.js', $out['javascript']);
        $this->assertArrayHasKey('avstreams.vue.ts', $out['vue']);
    }

    public function test_generated_php_files_are_syntactically_valid(): void
    {
        $source = file_get_contents(__DIR__ . '/../../idl/echo_greeter.idl');
        $this->assertNotFalse($source);

        $compiler = new IdlCompiler();
        $out = $compiler->compile($source, 'php');

        foreach ($out['php'] as $rel => $code) {
            $tmp = tempnam(sys_get_temp_dir(), 'orb_php_');
            file_put_contents($tmp, $code);
            $exitCode = 0;
            $lines = [];
            exec('php -l ' . escapeshellarg($tmp) . ' 2>&1', $lines, $exitCode);
            @unlink($tmp);
            $this->assertSame(0, $exitCode, "Syntax error in generated {$rel}: " . implode("\n", $lines));
        }
    }
}
