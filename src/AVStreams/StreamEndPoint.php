<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\AVStreams;

use NevesSoftware\Orb\Contracts\ServantInterface;
use NevesSoftware\Orb\Core\Orb;
use NevesSoftware\Orb\Exceptions\SystemException;
use NevesSoftware\Orb\Wire\GiopMessage;

/**
 * OMG CORBA AVStreams StreamEndPoint encapsulating transport channels & media flow delivery over Reverb WebSockets.
 */
final class StreamEndPoint implements ServantInterface
{
    private StreamState $state = StreamState::CREATED;
    private ?string $peerEndpointIor = null;
    private StreamQoS $qos;

    /** @var array<string, list<MediaFrame>> */
    private array $buffers = [];

    /** @var list<callable(MediaFrame): void> */
    private array $frameListeners = [];

    /** @var array<string, bool> */
    private array $subscribedChannels = [];

    public function __construct(
        private readonly Orb $orb,
        public readonly string $streamId,
        public readonly string $role = 'A', // 'A' (source/producer) or 'B' (sink/consumer)
        ?StreamQoS $qos = null,
        private readonly int $maxFramesPerFlow = 250,
    ) {
        $this->qos = $qos ?? new StreamQoS($streamId);
    }

    public function interfaceId(): string
    {
        return "IDL:omg.org/AVStreams/StreamEndPoint_{$this->role}:1.0";
    }

    public function state(): StreamState
    {
        return $this->state;
    }

    public function qos(): StreamQoS
    {
        return $this->qos;
    }

    public function flowChannel(string $flowName): string
    {
        return "orb.av.stream.{$this->streamId}.{$flowName}";
    }

    public function connect(string $peerEndpointIor, StreamQoS $qos): bool
    {
        $this->peerEndpointIor = $peerEndpointIor;
        $this->qos = $qos;
        $this->state = StreamState::BOUND;

        if ($this->role === 'B') {
            foreach ($qos->flows as $flow) {
                $this->subscribeFlow($flow->flowName);
            }
        }

        return true;
    }

    public function disconnect(string $flowName): void
    {
        unset($this->buffers[$flowName]);
        if ($flowName === '*' || $this->buffers === []) {
            $this->state = StreamState::STOPPED;
        }
    }

    public function changeQoS(StreamQoS $qos): bool
    {
        $this->qos = $qos;
        if ($this->role === 'B') {
            foreach ($qos->flows as $flow) {
                $this->subscribeFlow($flow->flowName);
            }
        }

        return true;
    }

    public function start(): void
    {
        if ($this->role === 'B') {
            foreach ($this->qos->flows as $flow) {
                $this->subscribeFlow($flow->flowName);
            }
        }
        $this->state = StreamState::STARTED;
    }

    public function pause(): void
    {
        $this->state = StreamState::PAUSED;
    }

    public function resume(): void
    {
        $this->state = StreamState::STARTED;
    }

    public function stop(): void
    {
        $this->state = StreamState::STOPPED;
    }

    public function destroy(): void
    {
        $this->buffers = [];
        $this->frameListeners = [];
        $this->state = StreamState::DESTROYED;
    }

    /**
     * Push a media frame from this endpoint onto the Reverb WebSocket flow channel (or ingest locally).
     */
    public function pushFrame(MediaFrame $frame): void
    {
        if ($this->role === 'A') {
            $channel = $this->flowChannel($frame->flowName);
            $giop = GiopMessage::request(
                requestId: "{$this->streamId}-{$frame->flowName}-{$frame->sequence}",
                sourceOrbId: $this->orb->orbId(),
                replyChannel: '',
                objectKey: "StreamEndPoint_{$this->streamId}_B",
                operation: 'pushFrame',
                arguments: [$frame->toArray()],
                oneway: true,
                serviceContexts: ['av_stream_id' => $this->streamId, 'flow_name' => $frame->flowName],
            );
            $this->orb->transport()->publish($channel, $giop);

            return;
        }

        $this->ingestFrame($frame);
    }

    /**
     * @param  callable(MediaFrame): void  $listener
     */
    public function onFrame(callable $listener): void
    {
        $this->frameListeners[] = $listener;
    }

    /**
     * @return list<MediaFrame>
     */
    public function pullFrames(string $flowName, int $limit = 50): array
    {
        $frames = $this->buffers[$flowName] ?? [];

        return array_slice($frames, -$limit);
    }

    public function ingestFrame(MediaFrame $frame): void
    {
        if ($this->state === StreamState::PAUSED || $this->state === StreamState::DESTROYED) {
            return;
        }

        $this->buffers[$frame->flowName][] = $frame;
        if (count($this->buffers[$frame->flowName]) > $this->maxFramesPerFlow) {
            array_shift($this->buffers[$frame->flowName]);
        }

        foreach ($this->frameListeners as $listener) {
            $listener($frame);
        }
    }

    public function peerEndpointIor(): ?string
    {
        return $this->peerEndpointIor;
    }

    public function dispatch(string $operation, array $arguments = [], array $context = []): mixed
    {
        $args = array_values($arguments);

        return match ($operation) {
            'connect' => $this->connect((string) ($args[0] ?? ''), StreamQoS::fromArray((array) ($args[1] ?? []))),
            'disconnect' => $this->handleVoid(fn () => $this->disconnect((string) ($args[0] ?? '*'))),
            'changeQoS' => $this->changeQoS(StreamQoS::fromArray((array) ($args[0] ?? []))),
            'pushFrame' => $this->handlePushFrame((array) ($args[0] ?? [])),
            'pullFrames' => array_map(
                static fn (MediaFrame $f): array => $f->toArray(),
                $this->pullFrames((string) ($args[0] ?? 'audio'), (int) ($args[1] ?? 50)),
            ),
            'start' => $this->handleVoid(fn () => $this->start()),
            'pause' => $this->handleVoid(fn () => $this->pause()),
            'resume' => $this->handleVoid(fn () => $this->resume()),
            'stop' => $this->handleVoid(fn () => $this->stop()),
            'destroy' => $this->handleVoid(fn () => $this->destroy()),
            default => throw new SystemException(SystemException::BAD_OPERATION, "Unknown StreamEndPoint operation [{$operation}]."),
        };
    }

    private function subscribeFlow(string $flowName): void
    {
        $channel = $this->flowChannel($flowName);
        if (isset($this->subscribedChannels[$channel])) {
            return;
        }

        $this->subscribedChannels[$channel] = true;
        $this->orb->transport()->subscribe($channel, function (GiopMessage $msg): void {
            $args = $msg->payload['arguments'] ?? [];
            if (is_array($args) && is_array($args[0] ?? null)) {
                $this->ingestFrame(MediaFrame::fromArray($args[0]));
            }
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function handlePushFrame(array $data): bool
    {
        $this->ingestFrame(MediaFrame::fromArray($data));

        return true;
    }

    private function handleVoid(callable $fn): null
    {
        $fn();

        return null;
    }
}
