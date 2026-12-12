<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Console;

use Illuminate\Console\Command;
use NevesSoftware\Orb\Contracts\ServantInterface;
use NevesSoftware\Orb\Core\DynamicServant;
use NevesSoftware\Orb\Core\Orb;
use NevesSoftware\Orb\Naming\NamingServant;
use NevesSoftware\Orb\Naming\NamingService;
use NevesSoftware\Orb\Wire\GiopMessage;

final class OrbServerCommand extends Command
{
    protected $signature = 'orb:server
        {--orb-id= : Override the ORB node ID}
        {--host= : Override the Laravel Reverb WebSocket host}
        {--port= : Override the Laravel Reverb WebSocket port}
        {--with-naming : Also mount the CosNaming NameService servant on this ORB}
        {--register-naming : Register activated servants with the NameServer}
        {--once : Initialize servants and exit immediately without entering the event loop}';

    protected $description = 'Start the CORBA-like ORB server connected to Laravel Reverb WebSockets';

    public function handle(Orb $orb, NamingService $namingService): int
    {
        $configuredServants = (array) config('orb.servants', []);

        foreach ($configuredServants as $objectKey => $servantClass) {
            $instance = $this->laravel->make($servantClass);
            if (! $instance instanceof ServantInterface) {
                $instance = new DynamicServant("IDL:App/{$objectKey}:1.0", target: $instance);
            }
            $ior = $orb->activateServant((string) $objectKey, $instance);
            $this->info("Activated servant [{$objectKey}] -> {$ior->toCorbaloc()}");
            $this->line("  IOR: {$ior->toString()}");

            if ((bool) $this->option('register-naming')) {
                $namingService->rebind((string) $objectKey, $ior->toString());
            }
        }

        if ((bool) $this->option('with-naming')) {
            $namingObjectKey = (string) config('orb.naming.object_key', 'NameService');
            $namingServant = new NamingServant($namingService);
            $namingIor = $orb->activateServant($namingObjectKey, $namingServant);

            $orb->transport()->subscribe($orb->namingChannel(), static function (GiopMessage $msg) use ($orb, $namingServant): void {
                $reply = null;
                if ($msg->objectKey === '' || $msg->objectKey === 'NameService') {
                    $tempPoa = $orb->poa();
                    $reply = $tempPoa->handleGiopMessage($msg);
                }
                if ($reply !== null && $msg->replyChannel !== '') {
                    $orb->transport()->publish($msg->replyChannel, $reply);
                }
            });

            $this->info("Mounted CosNaming [{$namingObjectKey}] -> {$namingIor->toCorbaloc()}");
        }

        $this->info("ORB [{$orb->orbId()}] listening on Reverb channel [{$orb->nodeChannel()}].");

        if ((bool) $this->option('once')) {
            $orb->init();
            $orb->shutdown();

            return self::SUCCESS;
        }

        $orb->run();

        return self::SUCCESS;
    }
}
