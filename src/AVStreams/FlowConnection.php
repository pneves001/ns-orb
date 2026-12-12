<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\AVStreams;

use NevesSoftware\Orb\Contracts\ServantInterface;
use NevesSoftware\Orb\Core\Orb;
use NevesSoftware\Orb\Exceptions\SystemException;

/**
 * OMG CORBA AVStreams FlowConnection binding an individual media sub-flow (e.g. audio or video).
 */
final class FlowConnection implements ServantInterface
{
    private ?string $producerIor = null;
    private ?string $consumerIor = null;
    private QoS $qos;
    private StreamState $state = StreamState::CREATED;

    public function __construct(
        private readonly Orb $orb,
        public readonly string $flowName,
        ?QoS $qos = null,
    ) {
        $this->qos = $qos ?? new QoS($this->flowName);
    }

    public function interfaceId(): string
    {
        return 'IDL:omg.org/AVStreams/FlowConnection:1.0';
    }

    public function state(): StreamState
    {
        return $this->state;
    }

    public function qos(): QoS
    {
        return $this->qos;
    }

    public function bindEndpoints(string $producerIor, string $consumerIor, QoS $qos): bool
    {
        $this->producerIor = $producerIor;
        $this->consumerIor = $consumerIor;
        $this->qos = $qos;
        $this->state = StreamState::BOUND;

        return true;
    }

    public function startFlow(): void
    {
        $this->state = StreamState::STARTED;
    }

    public function stopFlow(): void
    {
        $this->state = StreamState::STOPPED;
    }

    public function dropFlow(): void
    {
        if ($this->producerIor !== null) {
            $this->orb->stringToObject($this->producerIor)->invoke('disconnect', [$this->flowName], oneway: true);
        }
        if ($this->consumerIor !== null) {
            $this->orb->stringToObject($this->consumerIor)->invoke('disconnect', [$this->flowName], oneway: true);
        }
        $this->state = StreamState::DESTROYED;
    }

    public function modifyQoS(QoS $qos): bool
    {
        $this->qos = $qos;

        return true;
    }

    public function dispatch(string $operation, array $arguments = [], array $context = []): mixed
    {
        $args = array_values($arguments);

        return match ($operation) {
            'bindEndpoints' => $this->bindEndpoints(
                (string) ($args[0] ?? ''),
                (string) ($args[1] ?? ''),
                QoS::fromArray((array) ($args[2] ?? [])),
            ),
            'startFlow' => $this->handleVoid(fn () => $this->startFlow()),
            'stopFlow' => $this->handleVoid(fn () => $this->stopFlow()),
            'dropFlow' => $this->handleVoid(fn () => $this->dropFlow()),
            'modifyQoS' => $this->modifyQoS(QoS::fromArray((array) ($args[0] ?? []))),
            default => throw new SystemException(SystemException::BAD_OPERATION, "Unknown FlowConnection operation [{$operation}]."),
        };
    }

    private function handleVoid(callable $fn): null
    {
        $fn();

        return null;
    }
}
