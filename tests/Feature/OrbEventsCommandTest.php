<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Tests\Feature;

use NevesSoftware\Orb\Tests\TestCase;

final class OrbEventsCommandTest extends TestCase
{
    public function test_orb_events_publish_listen_server_and_topics(): void
    {
        $this->artisan('orb:events', [
            'action' => 'server',
            '--once' => true,
        ])->assertSuccessful();

        $this->artisan('orb:events', [
            'action' => 'listen',
            'topic' => 'orders.*',
            '--once' => true,
        ])->assertSuccessful();

        $this->artisan('orb:events', [
            'action' => 'publish',
            'topic' => 'orders.created',
            '--payload' => '{"id":42}',
        ])->assertSuccessful();

        $this->artisan('orb:events', [
            'action' => 'topics',
        ])->assertSuccessful();
    }
}
