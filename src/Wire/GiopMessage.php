<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Wire;

use JsonException;
use NevesSoftware\Orb\Exceptions\SystemException;

final class GiopMessage
{
    public const PROTOCOL = 'NS-GIOP/1.0';

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $serviceContexts
     */
    public function __construct(
        public readonly GiopMessageType $type,
        public readonly string $requestId,
        public readonly string $sourceOrbId,
        public readonly string $replyChannel = '',
        public readonly string $objectKey = '',
        public readonly string $operation = '',
        public readonly array $payload = [],
        public readonly array $serviceContexts = [],
        public readonly ?GiopReplyStatus $replyStatus = null,
        public readonly ?GiopLocateStatus $locateStatus = null,
        public readonly bool $oneway = false,
    ) {
    }

    /**
     * @param  array<int|string, mixed>  $arguments
     * @param  array<string, mixed>  $serviceContexts
     */
    public static function request(
        string $requestId,
        string $sourceOrbId,
        string $replyChannel,
        string $objectKey,
        string $operation,
        array $arguments = [],
        bool $oneway = false,
        array $serviceContexts = [],
    ): self {
        return new self(
            type: GiopMessageType::REQUEST,
            requestId: $requestId,
            sourceOrbId: $sourceOrbId,
            replyChannel: $replyChannel,
            objectKey: $objectKey,
            operation: $operation,
            payload: ['arguments' => $arguments],
            serviceContexts: $serviceContexts,
            oneway: $oneway,
        );
    }

    /**
     * @param  array<string, mixed>  $serviceContexts
     */
    public static function reply(
        string $requestId,
        string $sourceOrbId,
        GiopReplyStatus $status,
        mixed $result = null,
        ?array $exception = null,
        ?string $forwardIor = null,
        array $serviceContexts = [],
    ): self {
        $payload = match ($status) {
            GiopReplyStatus::NO_EXCEPTION => ['result' => $result],
            GiopReplyStatus::LOCATION_FORWARD => ['forward_ior' => $forwardIor],
            GiopReplyStatus::USER_EXCEPTION, GiopReplyStatus::SYSTEM_EXCEPTION => ['exception' => $exception ?? []],
        };

        return new self(
            type: GiopMessageType::REPLY,
            requestId: $requestId,
            sourceOrbId: $sourceOrbId,
            payload: $payload,
            serviceContexts: $serviceContexts,
            replyStatus: $status,
        );
    }

    public static function locateRequest(
        string $requestId,
        string $sourceOrbId,
        string $replyChannel,
        string $objectKey,
    ): self {
        return new self(
            type: GiopMessageType::LOCATE_REQUEST,
            requestId: $requestId,
            sourceOrbId: $sourceOrbId,
            replyChannel: $replyChannel,
            objectKey: $objectKey,
        );
    }

    public static function locateReply(
        string $requestId,
        string $sourceOrbId,
        GiopLocateStatus $status,
        ?string $forwardIor = null,
    ): self {
        return new self(
            type: GiopMessageType::LOCATE_REPLY,
            requestId: $requestId,
            sourceOrbId: $sourceOrbId,
            payload: $forwardIor !== null ? ['forward_ior' => $forwardIor] : [],
            locateStatus: $status,
        );
    }

    public static function cancelRequest(string $requestId, string $sourceOrbId): self
    {
        return new self(
            type: GiopMessageType::CANCEL_REQUEST,
            requestId: $requestId,
            sourceOrbId: $sourceOrbId,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'protocol' => self::PROTOCOL,
            'type' => $this->type->value,
            'request_id' => $this->requestId,
            'source_orb_id' => $this->sourceOrbId,
            'reply_channel' => $this->replyChannel !== '' ? $this->replyChannel : null,
            'object_key' => $this->objectKey !== '' ? $this->objectKey : null,
            'operation' => $this->operation !== '' ? $this->operation : null,
            'oneway' => $this->oneway ? true : null,
            'reply_status' => $this->replyStatus?->value,
            'locate_status' => $this->locateStatus?->value,
            'payload' => $this->payload,
            'service_contexts' => $this->serviceContexts !== [] ? $this->serviceContexts : null,
        ], static fn (mixed $v): bool => $v !== null);
    }

    public function toJson(): string
    {
        try {
            return json_encode($this->toArray(), JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new SystemException(SystemException::MARSHAL, 'Failed to encode GIOP message: ' . $e->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $typeRaw = (string) ($data['type'] ?? '');
        $type = GiopMessageType::tryFrom($typeRaw);
        if ($type === null) {
            throw new SystemException(SystemException::MARSHAL, "Unsupported GIOP message type: {$typeRaw}");
        }

        $replyStatus = isset($data['reply_status'])
            ? GiopReplyStatus::tryFrom((string) $data['reply_status'])
            : null;
        $locateStatus = isset($data['locate_status'])
            ? GiopLocateStatus::tryFrom((string) $data['locate_status'])
            : null;

        return new self(
            type: $type,
            requestId: (string) ($data['request_id'] ?? ''),
            sourceOrbId: (string) ($data['source_orb_id'] ?? ''),
            replyChannel: (string) ($data['reply_channel'] ?? ''),
            objectKey: (string) ($data['object_key'] ?? ''),
            operation: (string) ($data['operation'] ?? ''),
            payload: is_array($data['payload'] ?? null) ? $data['payload'] : [],
            serviceContexts: is_array($data['service_contexts'] ?? null) ? $data['service_contexts'] : [],
            replyStatus: $replyStatus,
            locateStatus: $locateStatus,
            oneway: (bool) ($data['oneway'] ?? false),
        );
    }

    public static function fromJson(string $json): self
    {
        try {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new SystemException(SystemException::MARSHAL, 'Failed to decode GIOP message: ' . $e->getMessage());
        }

        return self::fromArray($decoded);
    }
}
