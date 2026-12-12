<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Events;

use NevesSoftware\Orb\Contracts\ServantInterface;
use NevesSoftware\Orb\Exceptions\SystemException;

/**
 * Exposes the ORB EventChannel as a CORBA POA Servant (`EventChannel`) for remote GIOP push/pull calls.
 */
final class EventChannelServant implements ServantInterface
{
    public function __construct(
        private readonly EventChannel $channel,
    ) {
    }

    public function interfaceId(): string
    {
        return 'IDL:omg.org/CosEventChannelAdmin/EventChannel:1.0';
    }

    public function dispatch(string $operation, array $arguments = [], array $context = []): mixed
    {
        $args = array_values($arguments);

        return match ($operation) {
            'push' => $this->handlePush($args),
            'publish' => $this->channel->publish(
                (string) ($args[0] ?? ''),
                $args[1] ?? null,
                is_array($args[2] ?? null) ? $args[2] : [],
            )->toArray(),
            'pull' => array_map(
                static fn (OrbEvent $e): array => $e->toArray(),
                $this->channel->pull((string) ($args[0] ?? '*'), (int) ($args[1] ?? 50)),
            ),
            'topics' => $this->channel->topics(),
            default => throw new SystemException(
                SystemException::BAD_OPERATION,
                "Unknown EventChannel operation [{$operation}]."
            ),
        };
    }

    /**
     * @param  array<int, mixed>  $args
     */
    private function handlePush(array $args): bool
    {
        if (is_array($args[0] ?? null)) {
            $this->channel->ingest(OrbEvent::fromArray($args[0]));

            return true;
        }

        $this->channel->publish((string) ($args[0] ?? ''), $args[1] ?? null);

        return true;
    }
}
