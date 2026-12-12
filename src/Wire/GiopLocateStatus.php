<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Wire;

enum GiopLocateStatus: string
{
    case UNKNOWN_OBJECT = 'UNKNOWN_OBJECT';
    case OBJECT_HERE = 'OBJECT_HERE';
    case OBJECT_FORWARD = 'OBJECT_FORWARD';
}
