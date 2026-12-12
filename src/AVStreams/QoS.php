<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\AVStreams;

final class QoS
{
    /**
     * @param  array<string, string>  $params
     */
    public function __construct(
        public readonly string $flowName,
        public readonly string $mediaType = 'audio',
        public readonly string $codec = 'opus',
        public readonly int $bitrateKbps = 128,
        public readonly int $sampleRate = 48000,
        public readonly int $channels = 2,
        public readonly int $width = 0,
        public readonly int $height = 0,
        public readonly int $fps = 0,
        public readonly array $params = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'flow_name' => $this->flowName,
            'media_type' => $this->mediaType,
            'codec' => $this->codec,
            'bitrate_kbps' => $this->bitrateKbps,
            'sample_rate' => $this->sampleRate,
            'channels' => $this->channels,
            'width' => $this->width,
            'height' => $this->height,
            'fps' => $this->fps,
            'params' => $this->params,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            flowName: (string) ($data['flow_name'] ?? $data['flowName'] ?? 'default'),
            mediaType: (string) ($data['media_type'] ?? $data['mediaType'] ?? 'audio'),
            codec: (string) ($data['codec'] ?? 'opus'),
            bitrateKbps: (int) ($data['bitrate_kbps'] ?? $data['bitrateKbps'] ?? 128),
            sampleRate: (int) ($data['sample_rate'] ?? $data['sampleRate'] ?? 48000),
            channels: (int) ($data['channels'] ?? 2),
            width: (int) ($data['width'] ?? 0),
            height: (int) ($data['height'] ?? 0),
            fps: (int) ($data['fps'] ?? 0),
            params: is_array($data['params'] ?? null) ? $data['params'] : [],
        );
    }
}
