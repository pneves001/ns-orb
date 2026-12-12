<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Core;

use NevesSoftware\Orb\Contracts\ServantInterface;
use NevesSoftware\Orb\Exceptions\SystemException;
use NevesSoftware\Orb\Exceptions\UserException;
use NevesSoftware\Orb\Wire\GiopLocateStatus;
use NevesSoftware\Orb\Wire\GiopMessage;
use NevesSoftware\Orb\Wire\GiopMessageType;
use NevesSoftware\Orb\Wire\GiopReplyStatus;
use NevesSoftware\Orb\Wire\Ior;
use Throwable;

final class PortableObjectAdapter
{
    /** @var array<string, ServantInterface> */
    private array $servants = [];

    /** @var array<string, string> Forwarded object keys -> target IOR strings */
    private array $forwards = [];

    /**
     * @param  array<string, mixed>  $reverbProfile
     */
    public function __construct(
        private readonly string $orbId,
        private readonly string $nodeChannel,
        private readonly array $reverbProfile = [],
    ) {
    }

    public function activateObject(string $objectKey, ServantInterface $servant): Ior
    {
        $this->servants[$objectKey] = $servant;
        unset($this->forwards[$objectKey]);

        return $this->createIor($objectKey, $servant->interfaceId());
    }

    public function deactivateObject(string $objectKey): void
    {
        unset($this->servants[$objectKey]);
    }

    public function registerForward(string $objectKey, string $targetIor): void
    {
        $this->forwards[$objectKey] = $targetIor;
    }

    public function findServant(string $objectKey): ?ServantInterface
    {
        return $this->servants[$objectKey] ?? null;
    }

    /**
     * @return array<string, ServantInterface>
     */
    public function activatedObjects(): array
    {
        return $this->servants;
    }

    public function createIor(string $objectKey, string $typeId = 'IDL:omg.org/CORBA/Object:1.0'): Ior
    {
        return new Ior(
            typeId: $typeId,
            orbId: $this->orbId,
            objectKey: $objectKey,
            channel: $this->nodeChannel,
            profiles: $this->reverbProfile !== [] ? [$this->reverbProfile] : [],
        );
    }

    public function handleGiopMessage(GiopMessage $message): ?GiopMessage
    {
        return match ($message->type) {
            GiopMessageType::REQUEST => $this->handleRequest($message),
            GiopMessageType::LOCATE_REQUEST => $this->handleLocateRequest($message),
            default => null,
        };
    }

    private function handleRequest(GiopMessage $message): ?GiopMessage
    {
        if (isset($this->forwards[$message->objectKey])) {
            if ($message->oneway) {
                return null;
            }

            return GiopMessage::reply(
                requestId: $message->requestId,
                sourceOrbId: $this->orbId,
                status: GiopReplyStatus::LOCATION_FORWARD,
                forwardIor: $this->forwards[$message->objectKey],
            );
        }

        $servant = $this->servants[$message->objectKey] ?? null;
        if ($servant === null) {
            if ($message->oneway) {
                return null;
            }

            return GiopMessage::reply(
                requestId: $message->requestId,
                sourceOrbId: $this->orbId,
                status: GiopReplyStatus::SYSTEM_EXCEPTION,
                exception: (new SystemException(
                    SystemException::OBJECT_NOT_EXIST,
                    "Object [{$message->objectKey}] is not activated on ORB [{$this->orbId}]."
                ))->toArray(),
            );
        }

        try {
            $arguments = $message->payload['arguments'] ?? [];
            if (! is_array($arguments)) {
                $arguments = [$arguments];
            }

            $result = $servant->dispatch($message->operation, $arguments, $message->serviceContexts);

            if ($message->oneway) {
                return null;
            }

            return GiopMessage::reply(
                requestId: $message->requestId,
                sourceOrbId: $this->orbId,
                status: GiopReplyStatus::NO_EXCEPTION,
                result: $result,
            );
        } catch (UserException $e) {
            if ($message->oneway) {
                return null;
            }

            return GiopMessage::reply(
                requestId: $message->requestId,
                sourceOrbId: $this->orbId,
                status: GiopReplyStatus::USER_EXCEPTION,
                exception: $e->toArray(),
            );
        } catch (SystemException $e) {
            if ($message->oneway) {
                return null;
            }

            return GiopMessage::reply(
                requestId: $message->requestId,
                sourceOrbId: $this->orbId,
                status: GiopReplyStatus::SYSTEM_EXCEPTION,
                exception: $e->toArray(),
            );
        } catch (Throwable $e) {
            if ($message->oneway) {
                return null;
            }

            return GiopMessage::reply(
                requestId: $message->requestId,
                sourceOrbId: $this->orbId,
                status: GiopReplyStatus::SYSTEM_EXCEPTION,
                exception: (new SystemException(
                    SystemException::INTERNAL,
                    $e->getMessage()
                ))->toArray(),
            );
        }
    }

    private function handleLocateRequest(GiopMessage $message): GiopMessage
    {
        if (isset($this->forwards[$message->objectKey])) {
            return GiopMessage::locateReply(
                requestId: $message->requestId,
                sourceOrbId: $this->orbId,
                status: GiopLocateStatus::OBJECT_FORWARD,
                forwardIor: $this->forwards[$message->objectKey],
            );
        }

        $exists = isset($this->servants[$message->objectKey]);

        return GiopMessage::locateReply(
            requestId: $message->requestId,
            sourceOrbId: $this->orbId,
            status: $exists ? GiopLocateStatus::OBJECT_HERE : GiopLocateStatus::UNKNOWN_OBJECT,
        );
    }
}
