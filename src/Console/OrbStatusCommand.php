<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Console;

use Illuminate\Console\Command;
use NevesSoftware\Orb\Core\Orb;
use NevesSoftware\Orb\InterOrb\PeerRegistry;
use NevesSoftware\Orb\Naming\NamingService;

final class OrbStatusCommand extends Command
{
    protected $signature = 'orb:status';

    protected $description = 'Display current ORB, Reverb WebSocket, CosNaming, and Inter-ORB status';

    public function handle(Orb $orb, NamingService $namingService, PeerRegistry $peers): int
    {
        $this->table(['Setting', 'Value'], [
            ['ORB ID', $orb->orbId()],
            ['Transport', (string) config('orb.transport', 'reverb')],
            ['Reverb Endpoint', sprintf('%s://%s:%d', config('orb.reverb.scheme', 'http'), config('orb.reverb.host', '127.0.0.1'), config('orb.reverb.port', 8080))],
            ['Node Channel', $orb->nodeChannel()],
            ['Naming Channel', $orb->namingChannel()],
            ['Configured Servants', (string) count((array) config('orb.servants', []))],
            ['CosNaming Bindings', (string) count($namingService->list())],
            ['Inter-ORB Peers', (string) count($peers->all())],
        ]);

        return self::SUCCESS;
    }
}
