<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\AVStreams;

final class MediaFrame
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public readonly string $streamId,
        public readonly string $flowName,
        public readonly string $mediaType,
        public readonly int $sequence,
        public readonly int $timestampMs,
        public readonly string $codec,
        public readonly string $dataBase64,
        public readonly bool $keyframe = false,
        public readonly array $metadata = [],
    ) {
    }

    public static function fromRawBytes(
        string $streamId,
        string $flowName,
        string $mediaType,
        int $sequence,
        string $codec,
        string $rawBytes,
        bool $keyframe = false,
        array $metadata = [],
        ?int $timestampMs = null,
    ): self {
        return new self(
            streamId: $streamId,
            flowName: $flowName,
            mediaType: $mediaType,
            sequence: $sequence,
            timestampMs: $timestampMs ?? (int) floor(microtime(true) * 1000),
            codec: $codec,
            dataBase64: base64_encode($rawBytes),
            keyframe: $keyframe,
            metadata: $metadata,
        );
    }

    public function rawBytes(): string
    {
        $decoded = base64_decode($this->dataBase64, true);

        return $decoded === false ? '' : $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'stream_id' => $this->streamId,
            'flow_name' => $this->flowName,
            'media_type' => $this->mediaType,
            'sequence' => $this->sequence,
            'timestamp_ms' => $this->timestampMs,
            'codec' => $this->codec,
            'keyframe' => $this->keyframe,
            'data_base64' => $this->dataBase64,
            'metadata' => $this->metadata,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            streamId: (string) ($data['stream_id'] ?? $data['streamId'] ?? ''),
            flowName: (string) ($data['flow_name'] ?? $data['flowName'] ?? ''),
            mediaType: (string) ($data['media_type'] ?? $data['mediaType'] ?? 'audio'),
            sequence: (int) ($data['sequence'] ?? 0),
            timestampMs: (int) ($data['timestamp_ms'] ?? $data['timestampMs'] ?? 0),
            codec: (string) ($data['codec'] ?? ''),
            dataBase64: (string) ($data['data_base64'] ?? $data['dataBase64'] ?? ''),
            keyframe: (bool) ($data['keyframe'] ?? false),
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
        );
    }
}
