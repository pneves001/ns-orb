<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Tests\Feature;

use NevesSoftware\Orb\Core\DynamicServant;
use NevesSoftware\Orb\Core\Orb;
use NevesSoftware\Orb\Core\PortableObjectAdapter;
use NevesSoftware\Orb\InterOrb\InterOrbBridge;
use NevesSoftware\Orb\InterOrb\PeerRegistry;
use NevesSoftware\Orb\Naming\InMemoryNamingStore;
use NevesSoftware\Orb\Naming\NamingServant;
use NevesSoftware\Orb\Naming\NamingService;
use NevesSoftware\Orb\Tests\TestCase;
use NevesSoftware\Orb\Transport\InMemoryTransport;

final class InterOrbBridgeTest extends TestCase
{
    public function test_inter_orb_ping_and_federated_naming_sync(): void
    {
        InMemoryTransport::resetBus('domain-php');
        InMemoryTransport::resetBus('domain-rust');

        $phpOrb = new Orb('php-orb', new InMemoryTransport('domain-php'));
        $rustOrb = new Orb('rust-orb', new InMemoryTransport('domain-rust'));

        // Mount a remote NamingService & Servant on domain-rust
        $rustNaming = new NamingService(new InMemoryNamingStore());
        $billingIor = $rustOrb->activateServant('Billing', new DynamicServant(
            interfaceId: 'IDL:Billing/Service:1.0',
            operations: ['charge' => fn (int $cents): array => ['charged' => $cents]],
        ));
        $rustNaming->rebind('InvoiceService', $billingIor->toString());

        $rustNamingPoa = new PortableObjectAdapter('rust-orb', $rustOrb->namingChannel());
        $rustNamingPoa->activateObject('NameService', new NamingServant($rustNaming));
        $rustOrb->transport()->subscribe($rustOrb->namingChannel(), static function ($msg) use ($rustOrb, $rustNamingPoa): void {
            $rep = $rustNamingPoa->handleGiopMessage($msg);
            if ($rep !== null && $msg->replyChannel !== '') {
                $rustOrb->transport()->publish($msg->replyChannel, $rep);
            }
        });

        $rustBridge = new InterOrbBridge($rustOrb, new PeerRegistry());
        $rustBridge->start();

        $peers = new PeerRegistry([
            'rust-billing' => [
                'orb_id' => 'rust-orb',
                'scheme' => 'http',
                'host' => '127.0.0.1',
                'port' => 8081,
                'app_id' => 'rust',
                'app_key' => 'rust-key',
                'app_secret' => 'rust-secret',
                'naming_prefix' => 'billing',
            ],
        ]);

        // Factory connects phpBridge to domain-rust transport for peer calls
        $phpBridge = new InterOrbBridge(
            localOrb: $phpOrb,
            peers: $peers,
            transportFactory: static fn (): InMemoryTransport => new InMemoryTransport('domain-rust'),
        );
        $phpBridge->start();

        $pong = $phpBridge->pingPeer('rust-billing');
        $this->assertSame('rust-orb', $pong['orb_id']);

        $localNaming = new NamingService(new InMemoryNamingStore());
        $synced = $phpBridge->syncNamingFromPeer('rust-billing', $localNaming);
        $this->assertSame(1, $synced);
        $this->assertSame($billingIor->toString(), $localNaming->resolve('billing/InvoiceService'));

        $this->assertSame(
            'corbaloc:reverb://rust-key@127.0.0.1:8081/rust-orb/InvoiceService',
            $phpBridge->buildPeerCorbaloc('rust-billing', 'InvoiceService')
        );
    }
}
