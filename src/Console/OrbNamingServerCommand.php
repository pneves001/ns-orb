<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Console;

use Illuminate\Console\Command;
use NevesSoftware\Orb\Core\Orb;
use NevesSoftware\Orb\Core\PortableObjectAdapter;
use NevesSoftware\Orb\Naming\NamingServant;
use NevesSoftware\Orb\Naming\NamingService;
use NevesSoftware\Orb\Wire\GiopMessage;

final class OrbNamingServerCommand extends Command
{
    protected $signature = 'orb:naming-server
        {--bind=* : Pre-bind entries in the form name=ior}
        {--unbind= : Unbind a name path and exit}
        {--resolve= : Resolve a name path and exit}
        {--list : List current bindings and exit}
        {--once : Initialize the Name Server and exit without entering the event loop}';

    protected $description = 'Start or manage the CORBA CosNaming Name Server over Laravel Reverb WebSockets';

    public function handle(Orb $orb, NamingService $namingService): int
    {
        foreach ((array) $this->option('bind') as $entry) {
            $entryStr = (string) $entry;
            if (! str_contains($entryStr, '=')) {
                $this->error("Invalid --bind format [{$entryStr}]. Expected name=ior.");

                return self::FAILURE;
            }
            [$name, $ior] = explode('=', $entryStr, 2);
            $namingService->rebind($name, $ior);
            $this->info("Bound [{$name}] -> {$ior}");
        }

        if ($unbind = $this->option('unbind')) {
            $namingService->unbind((string) $unbind);
            $this->info("Unbound [{$unbind}].");

            return self::SUCCESS;
        }

        if ($resolve = $this->option('resolve')) {
            $ior = $namingService->resolve((string) $resolve);
            $this->line($ior);

            return self::SUCCESS;
        }

        if ((bool) $this->option('list')) {
            $bindings = $namingService->list();
            if ($bindings === []) {
                $this->info('No CosNaming bindings registered.');

                return self::SUCCESS;
            }

            $rows = [];
            foreach ($bindings as $name => $record) {
                $rows[] = [$name, (string) ($record['type'] ?? ''), (string) ($record['ior'] ?? '')];
            }
            $this->table(['Name', 'Type', 'IOR'], $rows);

            return self::SUCCESS;
        }

        $objectKey = (string) config('orb.naming.object_key', 'NameService');
        $servant = new NamingServant($namingService);
        $ior = $orb->activateServant($objectKey, $servant);

        $namingPoa = new PortableObjectAdapter(
            orbId: $orb->orbId(),
            nodeChannel: $orb->namingChannel(),
            reverbProfile: $ior->primaryProfile() ?? [],
        );
        $namingPoa->activateObject($objectKey, $servant);

        $orb->transport()->subscribe($orb->namingChannel(), static function (GiopMessage $msg) use ($orb, $namingPoa): void {
            $reply = $namingPoa->handleGiopMessage($msg);
            if ($reply !== null && $msg->replyChannel !== '') {
                $orb->transport()->publish($msg->replyChannel, $reply);
            }
        });

        $this->info("CosNaming Name Server listening on Reverb channel [{$orb->namingChannel()}].");
        $this->line("  corbaloc: {$ior->toCorbaloc()}");
        $this->line("  IOR:      {$ior->toString()}");

        if ((bool) $this->option('once')) {
            $orb->init();
            $orb->shutdown();

            return self::SUCCESS;
        }

        $orb->run();

        return self::SUCCESS;
    }
}
