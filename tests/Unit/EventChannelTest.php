<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Tests\Unit;

use NevesSoftware\Orb\Core\Orb;
use NevesSoftware\Orb\Events\EventChannel;
use NevesSoftware\Orb\Events\EventChannelServant;
use NevesSoftware\Orb\Events\OrbEvent;
use NevesSoftware\Orb\Events\ShouldBroadcastToOrb;
use NevesSoftware\Orb\Tests\TestCase;
use NevesSoftware\Orb\Transport\InMemoryTransport;

final class EventChannelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        InMemoryTransport::resetBus('events-bus');
    }

    public function test_pub_sub_wildcard_dedup_and_pull_replay(): void
    {
        $publisherOrb = new Orb('pub-orb', new InMemoryTransport('events-bus'));
        $subscriberOrb = new Orb('sub-orb', new InMemoryTransport('events-bus'));

        $receivedExact = [];
        $receivedWildcard = [];

        $subId = $subscriberOrb->events()->subscribe('orders.created', static function (OrbEvent $evt) use (&$receivedExact): void {
            $receivedExact[] = $evt;
        });

        $subscriberOrb->events()->subscribe('orders.*', static function (OrbEvent $evt) use (&$receivedWildcard): void {
            $receivedWildcard[] = $evt;
        });

        $publisherOrb->events()->publish('orders.created', ['order_id' => 101]);
        $publisherOrb->events()->publish('orders.paid', ['order_id' => 101]);

        $this->assertCount(1, $receivedExact);
        $this->assertSame(101, $receivedExact[0]->payload['order_id']);
        // Deduplicated so exact + wildcard on same subscriber only sees each event once
        $this->assertCount(2, $receivedWildcard);

        // PullConsumer & Replay
        $pulled = $subscriberOrb->events()->pull('orders.paid');
        $this->assertCount(1, $pulled);
        $this->assertSame('orders.paid', $pulled[0]->topic);

        $replayed = [];
        $count = $subscriberOrb->events()->replay('orders.*', static function (OrbEvent $e) use (&$replayed): void {
            $replayed[] = $e->topic;
        });
        $this->assertSame(2, $count);
        $this->assertSame(['orders.created', 'orders.paid'], $replayed);

        // Unsubscribe stops future deliveries
        $subscriberOrb->events()->unsubscribe($subId);
        $publisherOrb->events()->publish('orders.created', ['order_id' => 102]);
        $this->assertCount(1, $receivedExact);
    }

    public function test_event_channel_servant_and_laravel_event_bridge(): void
    {
        $bus = new InMemoryTransport('default');
        $orb = new Orb('test-orb', $bus);
        $channel = $this->app->make(EventChannel::class);

        $captured = [];
        $channel->subscribe('billing.*', static function (OrbEvent $e) use (&$captured): void {
            $captured[] = $e;
        });

        // Dispatch a Laravel event implementing ShouldBroadcastToOrb
        event(new class implements ShouldBroadcastToOrb {
            public function orbTopic(): string
            {
                return 'billing.invoiced';
            }

            public function orbPayload(): array
            {
                return ['invoice' => 'INV-99'];
            }
        });

        $this->assertCount(1, $captured);
        $this->assertSame('billing.invoiced', $captured[0]->topic);
        $this->assertSame('INV-99', $captured[0]->payload['invoice']);

        // EventChannelServant pull via GIOP
        $ior = $orb->activateServant('EventChannel', new EventChannelServant($channel));
        $this->assertSame('IDL:omg.org/CosEventChannelAdmin/EventChannel:1.0', $ior->typeId);
        $pulled = (new EventChannelServant($channel))->dispatch('pull', ['billing.*']);
        $this->assertCount(1, $pulled);
        $this->assertSame('billing.invoiced', $pulled[0]['topic']);
    }
}
