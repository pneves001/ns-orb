<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Contracts;

use NevesSoftware\Orb\Wire\GiopMessage;

interface TransportInterface
{
    /**
     * Connect to the underlying WebSocket/Reverb transport.
     */
    public function connect(): void;

    /**
     * Disconnect cleanly from the transport.
     */
    public function disconnect(): void;

    /**
     * Whether the transport is currently connected.
     */
    public function isConnected(): bool;

    /**
     * Subscribe to an ORB channel (e.g., "orb.node.alpha", "orb.naming").
     *
     * @param  callable(GiopMessage): void  $handler
     */
    public function subscribe(string $channel, callable $handler): void;

    /**
     * Send a GIOP message to a target channel without waiting for a reply.
     */
    public function publish(string $channel, GiopMessage $message): void;

    /**
     * Send a GIOP request and await the correlated GIOP reply.
     */
    public function request(string $targetChannel, string $replyChannel, GiopMessage $request, float $timeoutSeconds = 10.0): GiopMessage;

    /**
     * Run the transport event loop until stopped (used by daemon commands).
     */
    public function runLoop(?callable $onTick = null, float $tickInterval = 1.0): void;

    /**
     * Stop a running event loop.
     */
    public function stopLoop(): void;
}
