<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Core;

use NevesSoftware\Orb\Exceptions\SystemException;
use NevesSoftware\Orb\Exceptions\UserException;
use NevesSoftware\Orb\Wire\GiopLocateStatus;
use NevesSoftware\Orb\Wire\GiopMessage;
use NevesSoftware\Orb\Wire\GiopReplyStatus;
use NevesSoftware\Orb\Wire\Ior;

final class ObjectProxy
{
    public function __construct(
        private readonly Orb $orb,
        private Ior $ior,
        private readonly int $maxForwards = 3,
    ) {
    }

    public function ior(): Ior
    {
        return $this->ior;
    }

    /**
     * Invoke a remote CORBA operation (Dynamic Invocation Interface).
     *
     * @param  array<int|string, mixed>  $arguments
     * @param  array<string, mixed>  $serviceContexts
     */
    public function invoke(
        string $operation,
        array $arguments = [],
        bool $oneway = false,
        ?float $timeoutSeconds = null,
        array $serviceContexts = [],
    ): mixed {
        $forwardsRemaining = $this->maxForwards;

        while (true) {
            $requestId = $this->orb->nextRequestId();
            $targetChannel = $this->ior->channel !== ''
                ? $this->ior->channel
                : $this->orb->nodeChannelFor($this->ior->orbId);
            $replyChannel = $this->orb->replyChannel();

            $message = $this->orb->security()->signMessage(GiopMessage::request(
                requestId: $requestId,
                sourceOrbId: $this->orb->orbId(),
                replyChannel: $replyChannel,
                objectKey: $this->ior->objectKey,
                operation: $operation,
                arguments: $arguments,
                oneway: $oneway,
                serviceContexts: $serviceContexts,
            ));

            if ($oneway) {
                $this->orb->transportForIor($this->ior)->publish($targetChannel, $message);

                return null;
            }

            $reply = $this->orb->transportForIor($this->ior)->request(
                $targetChannel,
                $replyChannel,
                $message,
                $timeoutSeconds ?? $this->orb->defaultTimeout(),
            );

            $status = $reply->replyStatus ?? GiopReplyStatus::SYSTEM_EXCEPTION;

            if ($status === GiopReplyStatus::LOCATION_FORWARD) {
                if ($forwardsRemaining <= 0) {
                    throw new SystemException(SystemException::TRANSIENT, 'Exceeded maximum GIOP LOCATION_FORWARD hops.');
                }
                $forwardRef = (string) ($reply->payload['forward_ior'] ?? '');
                $this->ior = Ior::parse($forwardRef);
                $forwardsRemaining--;
                continue;
            }

            if ($status === GiopReplyStatus::USER_EXCEPTION) {
                $exData = is_array($reply->payload['exception'] ?? null) ? $reply->payload['exception'] : [];
                throw UserException::fromArray($exData);
            }

            if ($status === GiopReplyStatus::SYSTEM_EXCEPTION) {
                $exData = is_array($reply->payload['exception'] ?? null) ? $reply->payload['exception'] : [];
                throw SystemException::fromArray($exData);
            }

            return $reply->payload['result'] ?? null;
        }
    }

    public function locate(?float $timeoutSeconds = null): GiopLocateStatus
    {
        $requestId = $this->orb->nextRequestId();
        $targetChannel = $this->ior->channel !== ''
            ? $this->ior->channel
            : $this->orb->nodeChannelFor($this->ior->orbId);

        $message = GiopMessage::locateRequest(
            requestId: $requestId,
            sourceOrbId: $this->orb->orbId(),
            replyChannel: $this->orb->replyChannel(),
            objectKey: $this->ior->objectKey,
        );

        $reply = $this->orb->transportForIor($this->ior)->request(
            $targetChannel,
            $this->orb->replyChannel(),
            $message,
            $timeoutSeconds ?? $this->orb->defaultTimeout(),
        );

        if ($reply->locateStatus === GiopLocateStatus::OBJECT_FORWARD) {
            $forwardRef = (string) ($reply->payload['forward_ior'] ?? '');
            if ($forwardRef !== '') {
                $this->ior = Ior::parse($forwardRef);
            }
        }

        return $reply->locateStatus ?? GiopLocateStatus::UNKNOWN_OBJECT;
    }

    public function __call(string $name, array $arguments): mixed
    {
        return $this->invoke($name, $arguments);
    }
}
