<?php

declare(strict_types=1);

namespace YasserElgammal\Green\Queue\Contracts;

interface LeasedQueueDriverInterface extends QueueDriverInterface
{
    public function delete(string $queue, string|int $id, ?int $attempt = null): void;

    public function release(string $queue, string|int $id, int $delay = 0, ?int $attempt = null): void;
}
