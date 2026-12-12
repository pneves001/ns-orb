<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Console;

use Illuminate\Console\Command;
use NevesSoftware\Orb\Core\Orb;
use NevesSoftware\Orb\InterOrb\InterOrbBridge;
use NevesSoftware\Orb\Naming\NamingService;

final class OrbInterOrbCommand extends Command
{
    protected $signature = 'orb:inter-orb
        {action=bridge : Action to run: bridge, ping, sync-naming, corbaloc, peers}
        {--peer= : Registered peer alias from config(orb.inter_orb.peers)}
        {--object= : Target object key for corbaloc generation}
        {--once : Initialize bridge and exit without entering the event loop}';

    protected $description = 'Manage and run Inter-ORB GIOP communication bridges across Reverb clusters';

    public function handle(Orb $orb, InterOrbBridge $bridge, NamingService $namingService): int
    {
        $action = (string) $this->argument('action');

        return match ($action) {
            'peers' => $this->handlePeers($bridge),
            'ping' => $this->handlePing($bridge),
            'sync-naming' => $this->handleSyncNaming($bridge, $namingService),
            'corbaloc' => $this->handleCorbaloc($bridge),
            'bridge' => $this->handleBridge($orb, $bridge),
            default => $this->unknownAction($action),
        };
    }

    private function handlePeers(InterOrbBridge $bridge): int
    {
        $peers = $bridge->peers()->all();
        if ($peers === []) {
            $this->info('No Inter-ORB peers configured.');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($peers as $alias => $peer) {
            $rows[] = [
                $alias,
                $peer['orb_id'],
                "{$peer['scheme']}://{$peer['host']}:{$peer['port']}",
                $peer['naming_prefix'],
            ];
        }
        $this->table(['Alias', 'ORB ID', 'Reverb Endpoint', 'Naming Prefix'], $rows);

        return self::SUCCESS;
    }

    private function handlePing(InterOrbBridge $bridge): int
    {
        $peer = (string) $this->option('peer');
        if ($peer === '') {
            $this->error('Please specify --peer=<alias>.');

            return self::FAILURE;
        }

        $pong = $bridge->pingPeer($peer);
        $this->info("Peer [{$peer}] responded: " . json_encode($pong, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    private function handleSyncNaming(InterOrbBridge $bridge, NamingService $namingService): int
    {
        $peer = (string) $this->option('peer');
        if ($peer === '') {
            $this->error('Please specify --peer=<alias>.');

            return self::FAILURE;
        }

        $count = $bridge->syncNamingFromPeer($peer, $namingService);
        $this->info("Synchronized {$count} CosNaming binding(s) from peer [{$peer}].");

        return self::SUCCESS;
    }

    private function handleCorbaloc(InterOrbBridge $bridge): int
    {
        $peer = (string) $this->option('peer');
        $object = (string) ($this->option('object') ?: 'NameService');
        if ($peer === '') {
            $this->error('Please specify --peer=<alias>.');

            return self::FAILURE;
        }

        $this->line($bridge->buildPeerCorbaloc($peer, $object));

        return self::SUCCESS;
    }

    private function handleBridge(Orb $orb, InterOrbBridge $bridge): int
    {
        $bridge->start();
        $channel = (string) config('orb.inter_orb.bridge_channel', 'orb.inter');
        $this->info("Inter-ORB GIOP bridge active on [{$channel}] for ORB [{$orb->orbId()}].");

        if ((bool) $this->option('once')) {
            $orb->shutdown();

            return self::SUCCESS;
        }

        $orb->run();

        return self::SUCCESS;
    }

    private function unknownAction(string $action): int
    {
        $this->error("Unknown action [{$action}]. Expected: bridge, ping, sync-naming, corbaloc, peers.");

        return self::FAILURE;
    }
}
