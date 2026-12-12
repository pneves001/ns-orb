<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\AVStreams;

use NevesSoftware\Orb\Core\Orb;

/**
 * Fluent facade on Orb::av() for OMG CORBA Audio/Video Streams.
 */
final class AVStreamsManager
{
    /** @var array<string, MMDevice> */
    private array $devices = [];

    private ?StreamCtrl $streamCtrl = null;

    public function __construct(
        private readonly Orb $orb,
    ) {
    }

    /**
     * @param  list<QoS>  $supportedQoS
     * @param  list<string>  $supportedCodecs
     */
    public function createMMDevice(
        string $deviceName,
        string $direction = 'source',
        array $supportedQoS = [],
        array $supportedCodecs = ['opus', 'aac', 'pcm', 'vp8', 'vp9', 'h264', 'av1'],
    ): MMDevice {
        $device = new MMDevice($this->orb, $deviceName, $direction, $supportedQoS, $supportedCodecs);
        $this->orb->activateServant("AV_MMDevice_{$deviceName}", $device);
        $this->devices[$deviceName] = $device;

        return $device;
    }

    public function deviceIor(string $deviceName): string
    {
        return $this->orb->objectToString("AV_MMDevice_{$deviceName}");
    }

    public function streamCtrl(): StreamCtrl
    {
        if ($this->streamCtrl === null) {
            $this->streamCtrl = new StreamCtrl($this->orb);
            $this->orb->activateServant('AV_StreamCtrl', $this->streamCtrl);
        }

        return $this->streamCtrl;
    }

    /**
     * @return array<string, MMDevice>
     */
    public function devices(): array
    {
        return $this->devices;
    }
}
