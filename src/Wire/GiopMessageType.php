<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Wire;

enum GiopMessageType: string
{
    case REQUEST = 'Request';
    case REPLY = 'Reply';
    case CANCEL_REQUEST = 'CancelRequest';
    case LOCATE_REQUEST = 'LocateRequest';
    case LOCATE_REPLY = 'LocateReply';
    case CLOSE_CONNECTION = 'CloseConnection';
    case MESSAGE_ERROR = 'MessageError';
}
