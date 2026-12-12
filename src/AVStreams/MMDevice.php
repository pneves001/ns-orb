<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\AVStreams;

use NevesSoftware\Orb\Contracts\ServantInterface;
use NevesSoftware\Orb\Core\Orb;
use NevesSoftware\Orb\Exceptions\SystemException;

/**
 * OMG CORBA AVStreams Multimedia Device (MMDevice) Factory.
 * Spawns and activates StreamEndPoint & VDev servants on the ORB POA for each stream binding.
 */
final class MMDevice implements ServantInterface
{
    /** @var array<string, StreamEndPoint> */
    private array $endpoints = [];

    /** @var array<string, VDev> */
    private array $vdevs = [];

    /** @var list<callable(StreamEndPoint, VDev): void> */
    private array $onCreatedListeners = [];

    /**
     * @param  list<QoS>  $supportedQoS
     * @param  list<string>  $supportedCodecs
     */
    public function __construct(
        private readonly Orb $orb,
        public readonly string $deviceName,
        public readonly string $direction = 'source', // 'source' (A) or 'sink' (B)
        private readonly array $supportedQoS = [],
        private readonly array $supportedCodecs = ['opus', 'aac', 'pcm', 'vp8', 'vp9', 'h264', 'av1'],
    ) {
    }

    public function interfaceId(): string
    {
        return 'IDL:omg.org/AVStreams/MMDevice:1.0';
    }

    /**
     * @param  callable(StreamEndPoint, VDev): void  $listener
     */
    public function onEndpointCreated(callable $listener): void
    {
        $this->onCreatedListeners[] = $listener;
    }

    public function endpoint(string $streamId): ?StreamEndPoint
    {
        return $this->endpoints[$streamId] ?? null;
    }

    public function vdev(string $streamId): ?VDev
    {
        return $this->vdevs[$streamId] ?? null;
    }

    public function createEndpoint(string $streamId, StreamQoS $qos): string
    {
        $role = $this->direction === 'sink' ? 'B' : 'A';
        $endpoint = new StreamEndPoint($this->orb, $streamId, $role, $qos);
        $objectKey = "AV_EndPoint_{$this->deviceName}_{$streamId}_{$role}";
        $ior = $this->orb->activateServant($objectKey, $endpoint);
        $this->endpoints[$streamId] = $endpoint;

        if (isset($this->vdevs[$streamId])) {
            foreach ($this->onCreatedListeners as $listener) {
                $listener($endpoint, $this->vdevs[$streamId]);
            }
        }

        return $ior->toString();
    }

    public function createVDev(string $streamId, StreamQoS $qos): string
    {
        $vdev = new VDev($this->deviceName, $qos, $this->supportedCodecs);
        $objectKey = "AV_VDev_{$this->deviceName}_{$streamId}";
        $ior = $this->orb->activateServant($objectKey, $vdev);
        $this->vdevs[$streamId] = $vdev;

        if (isset($this->endpoints[$streamId])) {
            foreach ($this->onCreatedListeners as $listener) {
                $listener($this->endpoints[$streamId], $vdev);
            }
        }

        return $ior->toString();
    }

    /**
     * @return list<QoS>
     */
    public function supportedQoS(): array
    {
        if ($this->supportedQoS !== []) {
            return $this->supportedQoS;
        }

        return [
            new QoS('audio', 'audio', 'opus', bitrateKbps: 128, sampleRate: 48000, channels: 2),
            new QoS('video', 'video', 'vp8', bitrateKbps: 1500, width: 1280, height: 720, fps: 30),
        ];
    }

    public function dispatch(string $operation, array $arguments = [], array $context = []): mixed
    {
        $args = array_values($arguments);

        return match ($operation) {
            '_get_deviceName', 'deviceName' => $this->deviceName,
            '_get_direction', 'direction' => $this->direction,
            'supportedQoS' => array_map(static fn (QoS $q): array => $q->toArray(), $this->supportedQoS()),
            'createEndpoint', 'create_A', 'create_B' => $this->createEndpoint(
                (string) ($args[0] ?? ''),
                StreamQoS::fromArray((array) ($args[1] ?? [])),
            ),
            'createVDev' => $this->createVDev(
                (string) ($args[0] ?? ''),
                StreamQoS::fromArray((array) ($args[1] ?? [])),
            ),
            default => throw new SystemException(SystemException::BAD_OPERATION, "Unknown MMDevice operation [{$operation}]."),
        };
    }
}
