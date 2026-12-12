<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Console;

use Illuminate\Console\Command;

final class OrbInstallCommand extends Command
{
    protected $signature = 'orb:install
        {--with-reverb : Also invoke reverb:install if available}
        {--force : Overwrite existing config and sample IDL files}';

    protected $description = 'Install the ns-orb CORBA ORB configuration, sample IDL, and Laravel Reverb defaults';

    public function handle(): int
    {
        $this->call('vendor:publish', [
            '--tag' => 'orb-config',
            '--force' => (bool) $this->option('force'),
        ]);

        $idlDir = (string) config('orb.idl.source_dir', base_path('idl'));
        if (! is_dir($idlDir)) {
            mkdir($idlDir, 0775, true);
        }

        $sampleTarget = "{$idlDir}/echo_greeter.idl";
        $sampleSource = __DIR__ . '/../../idl/echo_greeter.idl';
        if (is_file($sampleSource) && (! is_file($sampleTarget) || (bool) $this->option('force'))) {
            copy($sampleSource, $sampleTarget);
            $this->info("Published sample IDL: {$sampleTarget}");
        }

        if ((bool) $this->option('with-reverb')) {
            try {
                $this->call('reverb:install');
            } catch (\Throwable $e) {
                $this->warn("Skipped reverb:install ({$e->getMessage()}).");
            }
        }

        $this->newLine();
        $this->info('ns-orb installed. Ensure these variables are configured in your .env:');
        $this->line('  ORB_ID=laravel-orb');
        $this->line('  ORB_TRANSPORT=reverb');
        $this->line('  ORB_REVERB_HOST=127.0.0.1');
        $this->line('  ORB_REVERB_PORT=8080');
        $this->line('  ORB_REVERB_APP_ID=ns-orb');
        $this->line('  ORB_REVERB_APP_KEY=ns-orb-key');
        $this->line('  ORB_REVERB_APP_SECRET=ns-orb-secret');

        return self::SUCCESS;
    }
}
