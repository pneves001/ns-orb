<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Wire;

enum GiopReplyStatus: string
{
    case NO_EXCEPTION = 'NO_EXCEPTION';
    case USER_EXCEPTION = 'USER_EXCEPTION';
    case SYSTEM_EXCEPTION = 'SYSTEM_EXCEPTION';
    case LOCATION_FORWARD = 'LOCATION_FORWARD';
}
