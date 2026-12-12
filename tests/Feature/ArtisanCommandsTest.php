<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Tests\Feature;

use NevesSoftware\Orb\Tests\TestCase;

final class ArtisanCommandsTest extends TestCase
{
    public function test_orb_status_and_naming_server_commands(): void
    {
        $this->artisan('orb:status')->assertSuccessful();

        $this->artisan('orb:naming-server', [
            '--bind' => ['demo/Greeter=NSIOR:test123'],
            '--once' => true,
        ])->assertSuccessful();

        $this->artisan('orb:naming-server', [
            '--resolve' => 'demo/Greeter',
        ])->expectsOutput('NSIOR:test123')->assertSuccessful();

        $this->artisan('orb:naming-server', [
            '--list' => true,
        ])->assertSuccessful();

        $this->artisan('orb:naming-server', [
            '--unbind' => 'demo/Greeter',
        ])->assertSuccessful();
    }

    public function test_orb_server_and_inter_orb_once_commands(): void
    {
        $this->artisan('orb:server', ['--once' => true, '--with-naming' => true])
            ->assertSuccessful();

        $this->artisan('orb:inter-orb', ['action' => 'peers'])
            ->assertSuccessful();

        $this->artisan('orb:inter-orb', ['action' => 'bridge', '--once' => true])
            ->assertSuccessful();
    }

    public function test_orb_idl_make_validate_inspect_and_compile(): void
    {
        $tmpDir = sys_get_temp_dir() . '/ns-orb-idl-test-' . uniqid('', true);
        mkdir($tmpDir, 0775, true);

        try {
            $idlPath = __DIR__ . '/../../idl/echo_greeter.idl';

            $this->artisan('orb:idl', [
                'action' => 'validate',
                'target' => $idlPath,
            ])->assertSuccessful();

            $this->artisan('orb:idl', [
                'action' => 'inspect',
                'target' => $idlPath,
            ])->assertSuccessful();

            $this->artisan('orb:idl', [
                'action' => 'compile',
                'target' => $idlPath,
                '--lang' => 'all',
                '--out' => $tmpDir,
            ])->assertSuccessful();

            $this->assertFileExists("{$tmpDir}/php/Demo/GreeterStub.php");
            $this->assertFileExists("{$tmpDir}/rust/demo.rs");
            $this->assertFileExists("{$tmpDir}/go/demo.go");
            $this->assertFileExists("{$tmpDir}/dart/demo.dart");
            $this->assertFileExists("{$tmpDir}/inertia/demo.ts");
            $this->assertFileExists("{$tmpDir}/typescript/demo.ts");
            $this->assertFileExists("{$tmpDir}/javascript/demo.js");
            $this->assertFileExists("{$tmpDir}/javascript/demo.d.ts");
            $this->assertFileExists("{$tmpDir}/vue/demo.vue.ts");
        } finally {
            $this->deleteDir($tmpDir);
        }
    }

    private function deleteDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = "{$dir}/{$entry}";
            is_dir($path) ? $this->deleteDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
