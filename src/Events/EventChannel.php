<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Events;

use Illuminate\Contracts\Events\Dispatcher;
use NevesSoftware\Orb\Contracts\TransportInterface;
use NevesSoftware\Orb\Wire\GiopMessage;

/**
 * CORBA CosEvent-inspired Push/Pull Event Channel over Laravel Reverb WebSockets.
 */
final class EventChannel
{
    /** @var array<string, array{pattern: string, listener: callable(OrbEvent): void}> */
    private array $subscriptions = [];

    /** @var array<string, bool> */
    private array $subscribedWireChannels = [];

    /** @var list<OrbEvent> */
    private array $buffer = [];

    private int $sequence = 0;

    public function __construct(
        private readonly string $orbId,
        private readonly TransportInterface $transport,
        private readonly string $channelPrefix = 'orb.event',
        private readonly int $maxBufferSize = 200,
        private readonly ?Dispatcher $laravelEvents = null,
    ) {
    }

    public function wireChannel(string $topic): string
    {
        // Wildcard patterns subscribe to the shared firehose channel so glob matching works cleanly
        if (str_contains($topic, '*')) {
            return "{$this->channelPrefix}.*";
        }

        return "{$this->channelPrefix}.{$topic}";
    }

    /**
     * Publish an event onto the ORB Event Channel (and firehose for wildcard listeners).
     *
     * @param  array<string, mixed>  $headers
     */
    public function publish(string $topic, mixed $payload = null, array $headers = []): OrbEvent
    {
        $event = new OrbEvent(
            eventId: sprintf('%s-evt-%d-%s', $this->orbId, ++$this->sequence, bin2hex(random_bytes(4))),
            topic: $topic,
            sourceOrbId: $this->orbId,
            payload: $payload,
            headers: $headers,
            timestamp: time(),
        );

        $giop = $event->toGiopMessage();
        $exactChannel = "{$this->channelPrefix}.{$topic}";
        $firehoseChannel = "{$this->channelPrefix}.*";

        $this->transport->publish($exactChannel, $giop);
        if ($firehoseChannel !== $exactChannel) {
            $this->transport->publish($firehoseChannel, $giop);
        }

        return $event;
    }

    /**
     * Subscribe to an ORB event topic (supports wildcards such as "orders.*" or "*").
     *
     * @param  callable(OrbEvent): void  $listener
     */
    public function subscribe(string $topicPattern, callable $listener): string
    {
        $id = 'sub-' . (++$this->sequence) . '-' . bin2hex(random_bytes(3));
        $this->subscriptions[$id] = [
            'pattern' => $topicPattern,
            'listener' => $listener,
        ];

        $wireChannel = $this->wireChannel($topicPattern);
        $this->ensureWireSubscription($wireChannel);

        return $id;
    }

    public function unsubscribe(string $subscriptionId): void
    {
        unset($this->subscriptions[$subscriptionId]);
    }

    /**
     * Pull buffered events matching a topic pattern (CORBA PullConsumer style).
     *
     * @return list<OrbEvent>
     */
    public function pull(string $topicPattern = '*', int $limit = 50): array
    {
        $matched = [];
        foreach ($this->buffer as $event) {
            if ($this->matches($topicPattern, $event->topic)) {
                $matched[] = $event;
            }
        }

        return array_slice($matched, -$limit);
    }

    /**
     * Replay buffered events to a callback.
     *
     * @param  callable(OrbEvent): void  $listener
     */
    public function replay(string $topicPattern, callable $listener, int $limit = 50): int
    {
        $events = $this->pull($topicPattern, $limit);
        foreach ($events as $event) {
            $listener($event);
        }

        return count($events);
    }

    /**
     * @return array<string, int>
     */
    public function topics(): array
    {
        $counts = [];
        foreach ($this->buffer as $event) {
            $counts[$event->topic] = ($counts[$event->topic] ?? 0) + 1;
        }

        return $counts;
    }

    public function ingest(OrbEvent $event): void
    {
        // Deduplicate events delivered via both exact & firehose wire channels
        foreach ($this->buffer as $existing) {
            if ($existing->eventId === $event->eventId) {
                return;
            }
        }

        $this->buffer[] = $event;
        if (count($this->buffer) > $this->maxBufferSize) {
            array_shift($this->buffer);
        }

        if ($this->laravelEvents !== null) {
            $this->laravelEvents->dispatch($event);
        }

        foreach ($this->subscriptions as $sub) {
            if ($this->matches($sub['pattern'], $event->topic)) {
                ($sub['listener'])($event);
            }
        }
    }

    public function matches(string $pattern, string $topic): bool
    {
        if ($pattern === '*' || $pattern === $topic) {
            return true;
        }

        $regex = '/^' . str_replace(['\*', '\?'], ['.*', '.'], preg_quote($pattern, '/')) . '$/';

        return preg_match($regex, $topic) === 1;
    }

    private function ensureWireSubscription(string $wireChannel): void
    {
        if (isset($this->subscribedWireChannels[$wireChannel])) {
            return;
        }

        $this->subscribedWireChannels[$wireChannel] = true;
        $this->transport->subscribe($wireChannel, function (GiopMessage $message): void {
            $event = OrbEvent::fromGiopMessage($message);
            if ($event !== null) {
                $this->ingest($event);
            }
        });
    }
}
