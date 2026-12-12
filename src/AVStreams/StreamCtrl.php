<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\AVStreams;

use NevesSoftware\Orb\Contracts\ServantInterface;
use NevesSoftware\Orb\Core\Orb;
use NevesSoftware\Orb\Exceptions\SystemException;
use NevesSoftware\Orb\Exceptions\UserException;

/**
 * OMG CORBA AVStreams StreamCtrl / Basic_StreamCtrl orchestrator.
 */
final class StreamCtrl implements ServantInterface
{
    public const STREAM_ERROR = 'IDL:omg.org/AVStreams/StreamError:1.0';

    /**
     * @var array<string, array{
     *   stream_id: string,
     *   source_endpoint_ior: string,
     *   sink_endpoint_ior: string,
     *   source_vdev_ior: string,
     *   sink_vdev_ior: string,
     *   state: StreamState,
     *   qos: StreamQoS,
     *   flows: array<string, FlowConnection>
     * }>
     */
    private array $streams = [];

    private int $sequence = 0;

    public function __construct(
        private readonly Orb $orb,
    ) {
    }

    public function interfaceId(): string
    {
        return 'IDL:omg.org/AVStreams/BasicStreamCtrl:1.0';
    }

    /**
     * Bind a source MMDevice (A) and a sink MMDevice (B) with negotiated VDev/StreamEndPoint/FlowConnections.
     *
     * @return array<string, mixed>
     */
    public function bindDevs(string $aDeviceIor, string $bDeviceIor, StreamQoS $qos): array
    {
        $streamId = sprintf('%s-av-%d-%s', $this->orb->orbId(), ++$this->sequence, bin2hex(random_bytes(3)));

        $aDev = $this->orb->stringToObject($aDeviceIor);
        $bDev = $this->orb->stringToObject($bDeviceIor);

        $aVdevIor = (string) $aDev->invoke('createVDev', [$streamId, $qos->toArray()]);
        $bVdevIor = (string) $bDev->invoke('createVDev', [$streamId, $qos->toArray()]);

        // Negotiate format on both VDevs
        $aVdev = $this->orb->stringToObject($aVdevIor);
        $bVdev = $this->orb->stringToObject($bVdevIor);
        foreach ($qos->flows as $flow) {
            $aVdev->invoke('setFormat', [$flow->flowName, $flow->codec]);
            $bVdev->invoke('setFormat', [$flow->flowName, $flow->codec]);
        }

        $aEndpointIor = (string) $aDev->invoke('createEndpoint', [$streamId, $qos->toArray()]);
        $bEndpointIor = (string) $bDev->invoke('createEndpoint', [$streamId, $qos->toArray()]);

        $aEp = $this->orb->stringToObject($aEndpointIor);
        $bEp = $this->orb->stringToObject($bEndpointIor);

        $aEp->invoke('connect', [$bEndpointIor, $qos->toArray()]);
        $bEp->invoke('connect', [$aEndpointIor, $qos->toArray()]);

        $flowConnections = [];
        foreach ($qos->flows as $flow) {
            $fc = new FlowConnection($this->orb, $flow->flowName, $flow);
            $fc->bindEndpoints($aEndpointIor, $bEndpointIor, $flow);
            $this->orb->activateServant("AV_Flow_{$streamId}_{$flow->flowName}", $fc);
            $flowConnections[$flow->flowName] = $fc;
        }

        $this->streams[$streamId] = [
            'stream_id' => $streamId,
            'source_endpoint_ior' => $aEndpointIor,
            'sink_endpoint_ior' => $bEndpointIor,
            'source_vdev_ior' => $aVdevIor,
            'sink_vdev_ior' => $bVdevIor,
            'state' => StreamState::BOUND,
            'qos' => $qos,
            'flows' => $flowConnections,
        ];

        return $this->formatBinding($streamId);
    }

    public function start(string $streamId): void
    {
        $stream = &$this->requireStream($streamId);
        $this->orb->stringToObject($stream['sink_endpoint_ior'])->invoke('start');
        $this->orb->stringToObject($stream['source_endpoint_ior'])->invoke('start');
        foreach ($stream['flows'] as $fc) {
            $fc->startFlow();
        }
        $stream['state'] = StreamState::STARTED;
    }

    public function pause(string $streamId): void
    {
        $stream = &$this->requireStream($streamId);
        $this->orb->stringToObject($stream['source_endpoint_ior'])->invoke('pause');
        $this->orb->stringToObject($stream['sink_endpoint_ior'])->invoke('pause');
        $stream['state'] = StreamState::PAUSED;
    }

    public function resume(string $streamId): void
    {
        $stream = &$this->requireStream($streamId);
        $this->orb->stringToObject($stream['sink_endpoint_ior'])->invoke('resume');
        $this->orb->stringToObject($stream['source_endpoint_ior'])->invoke('resume');
        $stream['state'] = StreamState::STARTED;
    }

    public function stop(string $streamId): void
    {
        $stream = &$this->requireStream($streamId);
        $this->orb->stringToObject($stream['source_endpoint_ior'])->invoke('stop');
        $this->orb->stringToObject($stream['sink_endpoint_ior'])->invoke('stop');
        foreach ($stream['flows'] as $fc) {
            $fc->stopFlow();
        }
        $stream['state'] = StreamState::STOPPED;
    }

    public function destroy(string $streamId): void
    {
        $stream = &$this->requireStream($streamId);
        foreach ($stream['flows'] as $flowName => $fc) {
            $fc->dropFlow();
            $this->orb->poa()->deactivateObject("AV_Flow_{$streamId}_{$flowName}");
        }
        $this->orb->stringToObject($stream['source_endpoint_ior'])->invoke('destroy');
        $this->orb->stringToObject($stream['sink_endpoint_ior'])->invoke('destroy');

        $srcEpIor = \NevesSoftware\Orb\Wire\Ior::parse($stream['source_endpoint_ior']);
        $sinkEpIor = \NevesSoftware\Orb\Wire\Ior::parse($stream['sink_endpoint_ior']);
        $srcVdevIor = \NevesSoftware\Orb\Wire\Ior::parse($stream['source_vdev_ior']);
        $sinkVdevIor = \NevesSoftware\Orb\Wire\Ior::parse($stream['sink_vdev_ior']);

        $this->orb->poa()->deactivateObject($srcEpIor->objectKey);
        $this->orb->poa()->deactivateObject($sinkEpIor->objectKey);
        $this->orb->poa()->deactivateObject($srcVdevIor->objectKey);
        $this->orb->poa()->deactivateObject($sinkVdevIor->objectKey);

        $stream['state'] = StreamState::DESTROYED;
    }

    public function modifyQoS(string $streamId, StreamQoS $qos): bool
    {
        $stream = &$this->requireStream($streamId);
        $aVdev = $this->orb->stringToObject($stream['source_vdev_ior']);
        $bVdev = $this->orb->stringToObject($stream['sink_vdev_ior']);
        foreach ($qos->flows as $flow) {
            $aVdev->invoke('modifyQoS', [$flow->toArray()]);
            $bVdev->invoke('modifyQoS', [$flow->toArray()]);
        }
        $this->orb->stringToObject($stream['source_endpoint_ior'])->invoke('changeQoS', [$qos->toArray()]);
        $this->orb->stringToObject($stream['sink_endpoint_ior'])->invoke('changeQoS', [$qos->toArray()]);
        $stream['qos'] = $qos;

        return true;
    }

    public function getState(string $streamId): StreamState
    {
        return $this->requireStream($streamId)['state'];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function listStreams(): array
    {
        $out = [];
        foreach (array_keys($this->streams) as $id) {
            $out[$id] = $this->formatBinding($id);
        }

        return $out;
    }

    public function dispatch(string $operation, array $arguments = [], array $context = []): mixed
    {
        $args = array_values($arguments);

        return match ($operation) {
            'bindDevs', 'bind_devs' => $this->bindDevs(
                (string) ($args[0] ?? ''),
                (string) ($args[1] ?? ''),
                StreamQoS::fromArray((array) ($args[2] ?? [])),
            ),
            'start' => $this->handleVoid(fn () => $this->start((string) ($args[0] ?? ''))),
            'pause' => $this->handleVoid(fn () => $this->pause((string) ($args[0] ?? ''))),
            'resume' => $this->handleVoid(fn () => $this->resume((string) ($args[0] ?? ''))),
            'stop' => $this->handleVoid(fn () => $this->stop((string) ($args[0] ?? ''))),
            'destroy' => $this->handleVoid(fn () => $this->destroy((string) ($args[0] ?? ''))),
            'modifyQoS' => $this->modifyQoS((string) ($args[0] ?? ''), StreamQoS::fromArray((array) ($args[1] ?? []))),
            'getState' => $this->getState((string) ($args[0] ?? ''))->value,
            'listStreams' => $this->listStreams(),
            default => throw new SystemException(SystemException::BAD_OPERATION, "Unknown StreamCtrl operation [{$operation}]."),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function &requireStream(string $streamId): array
    {
        if (! isset($this->streams[$streamId])) {
            throw new UserException(self::STREAM_ERROR, "Unknown stream [{$streamId}].", [
                'code' => 404,
                'reason' => "Unknown stream: {$streamId}",
            ]);
        }

        return $this->streams[$streamId];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatBinding(string $streamId): array
    {
        $s = $this->streams[$streamId];

        return [
            'stream_id' => $s['stream_id'],
            'source_endpoint_ior' => $s['source_endpoint_ior'],
            'sink_endpoint_ior' => $s['sink_endpoint_ior'],
            'source_vdev_ior' => $s['source_vdev_ior'],
            'sink_vdev_ior' => $s['sink_vdev_ior'],
            'state' => $s['state']->value,
            'qos' => $s['qos']->toArray(),
        ];
    }

    private function handleVoid(callable $fn): null
    {
        $fn();

        return null;
    }
}
