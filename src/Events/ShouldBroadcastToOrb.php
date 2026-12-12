<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Events;

interface ShouldBroadcastToOrb
{
    public function orbTopic(): string;

    /**
     * @return array<string, mixed>|mixed
     */
    public function orbPayload(): mixed;
}
