<?php

declare(strict_types=1);

namespace YasserElgammal\Green\Queue\Contracts;

use Throwable;
use YasserElgammal\Green\Queue\QuarantineRecord;

/**
 * Optional reliability capability for durable queue drivers.
 *
 * Implementations must archive and remove the live job atomically.
 */
interface QuarantineDriverInterface
{
    /**
     * @param array{id: string|int, payload: string, attempts: int} $job
     */
    public function quarantine(string $queue, array $job, Throwable $error, string $jobType): string|int;

    /** @return list<QuarantineRecord> */
    public function quarantined(?string $queue = null, int $limit = 50): array;

    /** Restore an isolated job and return its new live identifier. */
    public function revive(string|int $id, ?string $queue = null): string|int;

    /** Permanently remove one isolated job. */
    public function discardQuarantined(string|int $id): bool;
}
