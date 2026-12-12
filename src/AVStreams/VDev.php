<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\AVStreams;

use NevesSoftware\Orb\Contracts\ServantInterface;
use NevesSoftware\Orb\Exceptions\SystemException;
use NevesSoftware\Orb\Exceptions\UserException;

/**
 * OMG CORBA AVStreams Virtual Device (VDev) encapsulating media formats & codec parameters.
 */
final class VDev implements ServantInterface
{
    public const QOS_NOT_SUPPORTED = 'IDL:omg.org/AVStreams/QoSNotSupported:1.0';

    /** @var array<string, QoS> */
    private array $flows = [];

    /**
     * @param  list<string>  $supportedCodecs
     */
    public function __construct(
        public readonly string $deviceName,
        StreamQoS $initialQoS,
        private readonly array $supportedCodecs = ['opus', 'aac', 'pcm', 'vp8', 'vp9', 'h264', 'av1'],
    ) {
        foreach ($initialQoS->flows as $qos) {
            $this->flows[$qos->flowName] = $qos;
        }
    }

    public function interfaceId(): string
    {
        return 'IDL:omg.org/AVStreams/VDev:1.0';
    }

    public function setFormat(string $flowName, string $codec): bool
    {
        if ($this->supportedCodecs !== [] && ! in_array(strtolower($codec), array_map('strtolower', $this->supportedCodecs), true)) {
            throw new UserException(self::QOS_NOT_SUPPORTED, "Codec [{$codec}] is not supported by VDev [{$this->deviceName}].", [
                'flow_name' => $flowName,
                'reason' => "Unsupported codec: {$codec}",
            ]);
        }

        $current = $this->flows[$flowName] ?? new QoS($flowName);
        $this->flows[$flowName] = new QoS(
            flowName: $current->flowName,
            mediaType: $current->mediaType,
            codec: $codec,
            bitrateKbps: $current->bitrateKbps,
            sampleRate: $current->sampleRate,
            channels: $current->channels,
            width: $current->width,
            height: $current->height,
            fps: $current->fps,
            params: $current->params,
        );

        return true;
    }

    public function getFormat(string $flowName): string
    {
        return ($this->flows[$flowName] ?? new QoS($flowName))->codec;
    }

    public function modifyQoS(QoS $qos): bool
    {
        if ($this->supportedCodecs !== [] && ! in_array(strtolower($qos->codec), array_map('strtolower', $this->supportedCodecs), true)) {
            throw new UserException(self::QOS_NOT_SUPPORTED, "QoS codec [{$qos->codec}] is not supported.", [
                'flow_name' => $qos->flowName,
                'reason' => "Unsupported codec: {$qos->codec}",
            ]);
        }
        $this->flows[$qos->flowName] = $qos;

        return true;
    }

    public function getQoS(string $flowName): QoS
    {
        return $this->flows[$flowName] ?? new QoS($flowName);
    }

    public function dispatch(string $operation, array $arguments = [], array $context = []): mixed
    {
        $args = array_values($arguments);

        return match ($operation) {
            'setFormat' => $this->setFormat((string) ($args[0] ?? 'default'), (string) ($args[1] ?? 'opus')),
            'getFormat' => $this->getFormat((string) ($args[0] ?? 'default')),
            'modifyQoS' => $this->modifyQoS(QoS::fromArray((array) ($args[0] ?? []))),
            'getQoS' => $this->getQoS((string) ($args[0] ?? 'default'))->toArray(),
            default => throw new SystemException(SystemException::BAD_OPERATION, "Unknown VDev operation [{$operation}]."),
        };
    }
}
