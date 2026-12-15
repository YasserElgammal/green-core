<?php

declare(strict_types=1);

namespace YasserElgammal\Green\Queue;

enum QueueStatus: string
{
    case IDLE = 'idle';
    case COMPLETED = 'completed';
    case DEFERRED = 'deferred';
    case QUARANTINED = 'quarantined';
    case DISCARDED = 'discarded';
    case LEASE_LOST = 'lease_lost';
}
