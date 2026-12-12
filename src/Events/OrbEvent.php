<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Events;

use NevesSoftware\Orb\Wire\GiopMessage;

final class OrbEvent
{
    /**
     * @param  array<string, mixed>  $headers
     */
    public function __construct(
        public readonly string $eventId,
        public readonly string $topic,
        public readonly string $sourceOrbId,
        public readonly mixed $payload = null,
        public readonly array $headers = [],
        public readonly int $timestamp = 0,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'event_id' => $this->eventId,
            'topic' => $this->topic,
            'source_orb_id' => $this->sourceOrbId,
            'payload' => $this->payload,
            'headers' => $this->headers,
            'timestamp' => $this->timestamp > 0 ? $this->timestamp : time(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            eventId: (string) ($data['event_id'] ?? ''),
            topic: (string) ($data['topic'] ?? ''),
            sourceOrbId: (string) ($data['source_orb_id'] ?? ''),
            payload: $data['payload'] ?? null,
            headers: is_array($data['headers'] ?? null) ? $data['headers'] : [],
            timestamp: (int) ($data['timestamp'] ?? time()),
        );
    }

    public function toGiopMessage(string $objectKey = 'EventChannel'): GiopMessage
    {
        return GiopMessage::request(
            requestId: $this->eventId,
            sourceOrbId: $this->sourceOrbId,
            replyChannel: '',
            objectKey: $objectKey,
            operation: 'push',
            arguments: [$this->toArray()],
            oneway: true,
            serviceContexts: ['event_topic' => $this->topic],
        );
    }

    public static function fromGiopMessage(GiopMessage $message): ?self
    {
        $args = $message->payload['arguments'] ?? [];
        if (! is_array($args) || ! is_array($args[0] ?? null)) {
            return null;
        }

        return self::fromArray($args[0]);
    }
}
