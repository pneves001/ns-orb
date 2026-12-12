<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Console;

use Illuminate\Console\Command;
use NevesSoftware\Orb\AVStreams\QoS;
use NevesSoftware\Orb\AVStreams\StreamCtrl;
use NevesSoftware\Orb\AVStreams\StreamQoS;
use NevesSoftware\Orb\Core\Orb;

final class OrbAvCommand extends Command
{
    protected $signature = 'orb:av
        {action=server : Action: server, bind, control, devices, streams}
        {target? : Source MMDevice IOR or stream control command (start|stop|pause|resume|destroy)}
        {sink? : Sink MMDevice IOR (for bind) or stream ID (for control)}
        {--stream-name=av-session : Stream name for bind}
        {--flows=audio:opus,video:vp8 : Comma-separated flow:codec pairs}
        {--register-naming : Register StreamCtrl and default MMDevices in CosNaming}
        {--once : Initialize and exit without entering the event loop}';

    protected $description = 'Manage CORBA Audio/Video Streams (AVStreams) devices, StreamCtrl, and media flows over Laravel Reverb';

    public function handle(Orb $orb, StreamCtrl $streamCtrl): int
    {
        $action = (string) $this->argument('action');

        return match ($action) {
            'server' => $this->handleServer($orb, $streamCtrl),
            'bind' => $this->handleBind($orb, $streamCtrl),
            'control' => $this->handleControl($streamCtrl),
            'devices' => $this->handleDevices($orb),
            'streams' => $this->handleStreams($streamCtrl),
            default => $this->unknownAction($action),
        };
    }

    private function handleServer(Orb $orb, StreamCtrl $streamCtrl): int
    {
        $ctrlIor = $orb->activateServant('AV_StreamCtrl', $streamCtrl);
        $sourceDev = $orb->av()->createMMDevice('default-source', 'source');
        $sinkDev = $orb->av()->createMMDevice('default-sink', 'sink');

        $this->info("AVStreams StreamCtrl -> {$ctrlIor->toCorbaloc()}");
        $this->line("  StreamCtrl IOR: {$ctrlIor->toString()}");
        $this->line("  Source MMDevice ({$sourceDev->deviceName}): {$orb->av()->deviceIor('default-source')}");
        $this->line("  Sink   MMDevice ({$sinkDev->deviceName}): {$orb->av()->deviceIor('default-sink')}");

        if ((bool) $this->option('register-naming')) {
            $naming = $orb->naming();
            $naming->rebind('av/StreamCtrl', $ctrlIor->toString());
            $naming->rebind('av/devices/default-source', $orb->av()->deviceIor('default-source'));
            $naming->rebind('av/devices/default-sink', $orb->av()->deviceIor('default-sink'));
        }

        if ((bool) $this->option('once')) {
            $orb->init();
            $orb->shutdown();

            return self::SUCCESS;
        }

        $orb->run();

        return self::SUCCESS;
    }

    private function handleBind(Orb $orb, StreamCtrl $streamCtrl): int
    {
        $sourceIor = (string) ($this->argument('target') ?? '');
        $sinkIor = (string) ($this->argument('sink') ?? '');
        if ($sourceIor === '' || $sinkIor === '') {
            $this->error('Usage: php artisan orb:av bind <sourceDeviceIor> <sinkDeviceIor>');

            return self::FAILURE;
        }

        $flowSpecs = [];
        foreach (explode(',', (string) $this->option('flows')) as $pair) {
            [$flowName, $codec] = array_pad(explode(':', trim($pair), 2), 2, 'opus');
            $mediaType = str_contains(strtolower($flowName), 'video') ? 'video' : 'audio';
            $flowSpecs[] = new QoS($flowName, $mediaType, $codec);
        }

        $orb->init();
        $binding = $streamCtrl->bindDevs(
            $sourceIor,
            $sinkIor,
            new StreamQoS((string) $this->option('stream-name'), $flowSpecs),
        );

        $this->info("Bound AVStream [{$binding['stream_id']}] (state={$binding['state']})");
        $this->line('  Source EndPoint: ' . $binding['source_endpoint_ior']);
        $this->line('  Sink   EndPoint: ' . $binding['sink_endpoint_ior']);

        return self::SUCCESS;
    }

    private function handleControl(StreamCtrl $streamCtrl): int
    {
        $op = (string) ($this->argument('target') ?? '');
        $streamId = (string) ($this->argument('sink') ?? '');
        if ($op === '' || $streamId === '') {
            $this->error('Usage: php artisan orb:av control <start|stop|pause|resume|destroy> <streamId>');

            return self::FAILURE;
        }

        match ($op) {
            'start' => $streamCtrl->start($streamId),
            'stop' => $streamCtrl->stop($streamId),
            'pause' => $streamCtrl->pause($streamId),
            'resume' => $streamCtrl->resume($streamId),
            'destroy' => $streamCtrl->destroy($streamId),
            default => throw new \InvalidArgumentException("Unsupported AV control operation [{$op}]."),
        };

        $this->info("Executed [{$op}] on stream [{$streamId}].");

        return self::SUCCESS;
    }

    private function handleDevices(Orb $orb): int
    {
        $devices = $orb->av()->devices();
        if ($devices === []) {
            $this->info('No local AVStreams MMDevices registered.');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($devices as $dev) {
            $rows[] = [$dev->deviceName, $dev->direction, $orb->av()->deviceIor($dev->deviceName)];
        }
        $this->table(['Device Name', 'Direction', 'IOR'], $rows);

        return self::SUCCESS;
    }

    private function handleStreams(StreamCtrl $streamCtrl): int
    {
        $streams = $streamCtrl->listStreams();
        if ($streams === []) {
            $this->info('No active AVStreams bindings.');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($streams as $id => $s) {
            $rows[] = [$id, (string) $s['state'], (string) ($s['qos']['stream_name'] ?? '')];
        }
        $this->table(['Stream ID', 'State', 'Name'], $rows);

        return self::SUCCESS;
    }

    private function unknownAction(string $action): int
    {
        $this->error("Unknown orb:av action [{$action}]. Expected: server, bind, control, devices, streams.");

        return self::FAILURE;
    }
}
