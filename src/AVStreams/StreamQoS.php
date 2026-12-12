<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\AVStreams;

final class StreamQoS
{
    /**
     * @param  list<QoS>  $flows
     */
    public function __construct(
        public readonly string $streamName,
        public readonly array $flows = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'stream_name' => $this->streamName,
            'flows' => array_map(static fn (QoS $q): array => $q->toArray(), $this->flows),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $rawFlows = is_array($data['flows'] ?? null) ? $data['flows'] : [];
        $flows = [];
        foreach ($rawFlows as $f) {
            if ($f instanceof QoS) {
                $flows[] = $f;
            } elseif (is_array($f)) {
                $flows[] = QoS::fromArray($f);
            }
        }

        return new self(
            streamName: (string) ($data['stream_name'] ?? $data['streamName'] ?? 'av-stream'),
            flows: $flows,
        );
    }
}
