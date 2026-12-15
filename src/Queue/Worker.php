<?php
declare(strict_types=1);

namespace YasserElgammal\Green\Queue;

use RuntimeException;
use YasserElgammal\Green\Queue\Contracts\JobInterface;
use YasserElgammal\Green\Queue\Contracts\LeasedQueueDriverInterface;
use YasserElgammal\Green\Queue\Contracts\QuarantineDriverInterface;
use YasserElgammal\Green\Queue\Contracts\QueueDriverInterface;
use Throwable;

final class Worker
{
    private bool $shouldStop = false;

    public function __construct(private readonly QueueManager $manager) {}

    /**
     * Process the next available job.
     *
     * Returns true if a job was processed, false if the queue was empty.
     */
    public function processNext(
        string $queue = 'default',
        ?string $connection = null,
    ): bool {
        return $this->pulse($queue, $connection)->didWork();
    }

    /**
     * Execute one worker heartbeat and expose its exact outcome.
     */
    public function pulse(
        string $queue = 'default',
        ?string $connection = null,
    ): QueuePulse {
        $driver = $this->manager->connection($connection);
        $raw = $driver->pop($queue);

        if ($raw === null) {
            return new QueuePulse(QueueStatus::IDLE, $queue);
        }

        try {
            return $this->processClaim($driver, $queue, $raw);
        } catch (LeaseLostException) {
            return new QueuePulse(QueueStatus::LEASE_LOST, $queue, $raw['id'], $raw['attempts']);
        }
    }

    /** @param array{id: string|int, payload: string, attempts: int} $raw */
    private function processClaim(QueueDriverInterface $driver, string $queue, array $raw): QueuePulse
    {
        try {
            $job = $this->manager->decode($raw['payload']);
        } catch (Throwable $e) {
            return $this->recover($driver, $queue, $raw, null, $e, 1);
        }

        $maxAttempts = max(1, $job->maxAttempts());
        if ($raw['attempts'] > $maxAttempts) {
            return $this->recover(
                $driver,
                $queue,
                $raw,
                $job,
                new RuntimeException('The job exhausted its attempts before it could be acknowledged.'),
                $maxAttempts,
            );
        }

        try {
            $job->handle();
        } catch (Throwable $e) {
            return $this->recover($driver, $queue, $raw, $job, $e, $maxAttempts);
        }

        // Acknowledgement is deliberately outside the recovery block. If storage
        // is unavailable after successful work, the lease is left intact instead
        // of treating a completed job as an application failure.
        $this->acknowledge($driver, $queue, $raw);

        return new QueuePulse(
            QueueStatus::COMPLETED,
            $queue,
            $raw['id'],
            $raw['attempts'],
        );
    }

    /**
     * Run the worker loop.
     */
    public function run(
        string $queue = 'default',
        ?string $connection = null,
        int $sleep = 3,
        int $maxJobs = 0,
    ): void {
        $processed = 0;
        $this->installSignalHandlers();

        while (!$this->shouldStop) {
            $pulse = $this->pulse($queue, $connection);

            if (!$pulse->didWork()) {
                sleep($sleep);
                continue;
            }

            $processed++;

            if ($maxJobs > 0 && $processed >= $maxJobs) {
                break;
            }
        }
    }

    /** Signal the worker to stop after the current job. */
    public function stop(): void
    {
        $this->shouldStop = true;
    }

    private function recover(
        QueueDriverInterface $driver,
        string $queue,
        array $raw,
        ?JobInterface $job,
        Throwable $e,
        int $maxAttempts,
    ): QueuePulse {
        if ($raw['attempts'] >= $maxAttempts) {
            if ($driver instanceof QuarantineDriverInterface) {
                $quarantineId = $driver->quarantine(
                    $queue,
                    $raw,
                    $e,
                    $job !== null ? $job::class : $this->payloadType($raw['payload']),
                );

                return new QueuePulse(
                    QueueStatus::QUARANTINED,
                    $queue,
                    $raw['id'],
                    $raw['attempts'],
                    quarantineId: $quarantineId,
                );
            }

            $this->acknowledge($driver, $queue, $raw);

            return new QueuePulse(
                QueueStatus::DISCARDED,
                $queue,
                $raw['id'],
                $raw['attempts'],
            );
        }

        $retryDelay = max(0, $job?->retryDelay() ?? 0);
        if ($driver instanceof LeasedQueueDriverInterface) {
            $driver->release($queue, $raw['id'], $retryDelay, $raw['attempts']);
        } else {
            $driver->release($queue, $raw['id'], $retryDelay);
        }

        return new QueuePulse(
            QueueStatus::DEFERRED,
            $queue,
            $raw['id'],
            $raw['attempts'],
            nextAttemptIn: $retryDelay,
        );
    }

    /** @param array{id: string|int, attempts: int} $raw */
    private function acknowledge(QueueDriverInterface $driver, string $queue, array $raw): void
    {
        if ($driver instanceof LeasedQueueDriverInterface) {
            $driver->delete($queue, $raw['id'], $raw['attempts']);
        } else {
            $driver->delete($queue, $raw['id']);
        }
    }

    private function payloadType(string $payload): string
    {
        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            return is_string($decoded['class'] ?? null) ? $decoded['class'] : 'unreadable-payload';
        } catch (Throwable) {
            return 'unreadable-payload';
        }
    }

    private function installSignalHandlers(): void
    {
        if (!function_exists('pcntl_async_signals') || !function_exists('pcntl_signal')) {
            return;
        }

        pcntl_async_signals(true);

        foreach (['SIGTERM', 'SIGINT'] as $signalName) {
            if (defined($signalName)) {
                pcntl_signal(constant($signalName), fn () => $this->stop());
            }
        }
    }
}
