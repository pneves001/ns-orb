<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Transport;

use NevesSoftware\Orb\Contracts\TransportInterface;
use NevesSoftware\Orb\Exceptions\SystemException;
use NevesSoftware\Orb\Wire\GiopMessage;

/**
 * Deterministic in-memory GIOP bus for testing and single-process ORB execution.
 * Supports shared named buses so multiple ORB instances can communicate over one bus.
 */
final class InMemoryTransport implements TransportInterface
{
    /** @var array<string, array<string, list<callable(GiopMessage): void>>> */
    private static array $buses = [];

    private bool $connected = false;
    private bool $loopRunning = false;

    /** @var array<string, list<callable(GiopMessage): void>> */
    private array $localSubscriptions = [];

    public function __construct(
        private readonly string $busName = 'default',
    ) {
    }

    public static function resetBus(string $busName = 'default'): void
    {
        unset(self::$buses[$busName]);
    }

    public function connect(): void
    {
        $this->connected = true;
    }

    public function disconnect(): void
    {
        $this->connected = false;
        $this->loopRunning = false;
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    public function subscribe(string $channel, callable $handler): void
    {
        $this->localSubscriptions[$channel][] = $handler;
        self::$buses[$this->busName][$channel][] = $handler;
    }

    public function publish(string $channel, GiopMessage $message): void
    {
        if (! $this->connected) {
            $this->connect();
        }

        $handlers = self::$buses[$this->busName][$channel] ?? [];
        foreach ($handlers as $handler) {
            $handler($message);
        }
    }

    public function request(string $targetChannel, string $replyChannel, GiopMessage $request, float $timeoutSeconds = 10.0): GiopMessage
    {
        if (! $this->connected) {
            $this->connect();
        }

        /** @var GiopMessage|null $reply */
        $reply = null;

        if (! isset($this->localSubscriptions[$replyChannel])) {
            $this->subscribe($replyChannel, static function (GiopMessage $msg) use ($request, &$reply): void {
                if ($msg->requestId === $request->requestId) {
                    $reply = $msg;
                }
            });
        } else {
            // Ensure a temporary collector captures the response
            self::$buses[$this->busName][$replyChannel][] = static function (GiopMessage $msg) use ($request, &$reply): void {
                if ($msg->requestId === $request->requestId) {
                    $reply = $msg;
                }
            };
        }

        $this->publish($targetChannel, $request);

        if ($reply === null) {
            throw new SystemException(
                SystemException::TIMEOUT,
                "No GIOP reply received on [{$replyChannel}] for request [{$request->requestId}]."
            );
        }

        return $reply;
    }

    public function runLoop(?callable $onTick = null, float $tickInterval = 1.0): void
    {
        $this->connect();
        $this->loopRunning = true;

        if ($onTick !== null) {
            $onTick();
        }
    }

    public function stopLoop(): void
    {
        $this->loopRunning = false;
    }
}
