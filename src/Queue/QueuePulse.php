<?php

declare(strict_types=1);

namespace YasserElgammal\Green\Queue;

/**
 * The observable result of one worker heartbeat.
 *
 * A pulse deliberately describes queue work without leaking driver details.
 */
final readonly class QueuePulse
{
    public function __construct(
        public QueueStatus $status,
        public string $queue,
        public string|int|null $jobId = null,
        public int $attempt = 0,
        public ?int $nextAttemptIn = null,
        public string|int|null $quarantineId = null,
    ) {
    }

    public function didWork(): bool
    {
        return $this->status !== QueueStatus::IDLE;
    }
}
