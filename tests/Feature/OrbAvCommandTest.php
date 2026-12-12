<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Tests\Feature;

use NevesSoftware\Orb\Core\Orb;
use NevesSoftware\Orb\Tests\TestCase;

final class OrbAvCommandTest extends TestCase
{
    public function test_orb_av_server_bind_control_devices_and_streams(): void
    {
        $this->artisan('orb:av', [
            'action' => 'server',
            '--once' => true,
        ])->assertSuccessful();

        $orb = $this->app->make(Orb::class);
        $orb->av()->createMMDevice('cli-src', 'source');
        $orb->av()->createMMDevice('cli-sink', 'sink');
        $orb->init();

        $this->artisan('orb:av', ['action' => 'devices'])->assertSuccessful();

        $this->artisan('orb:av', [
            'action' => 'bind',
            'target' => $orb->av()->deviceIor('cli-src'),
            'sink' => $orb->av()->deviceIor('cli-sink'),
            '--flows' => 'audio:opus,video:vp8',
        ])->assertSuccessful();

        $this->artisan('orb:av', ['action' => 'streams'])->assertSuccessful();

        $streams = $orb->av()->streamCtrl()->listStreams();
        $streamId = (string) array_key_first($streams);
        $this->assertNotSame('', $streamId);

        $this->artisan('orb:av', [
            'action' => 'control',
            'target' => 'start',
            'sink' => $streamId,
        ])->assertSuccessful();

        $this->artisan('orb:av', [
            'action' => 'control',
            'target' => 'stop',
            'sink' => $streamId,
        ])->assertSuccessful();
    }
}
