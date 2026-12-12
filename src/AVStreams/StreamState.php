<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\AVStreams;

enum StreamState: string
{
    case CREATED = 'CREATED';
    case BOUND = 'BOUND';
    case STARTED = 'STARTED';
    case PAUSED = 'PAUSED';
    case STOPPED = 'STOPPED';
    case DESTROYED = 'DESTROYED';
}
