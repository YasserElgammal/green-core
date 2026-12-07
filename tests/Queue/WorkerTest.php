<?php

declare(strict_types=1);

namespace YasserElgammal\Green\Tests\Queue;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use YasserElgammal\Green\Queue\Contracts\JobInterface;
use YasserElgammal\Green\Queue\Contracts\QuarantineDriverInterface;
use YasserElgammal\Green\Queue\Contracts\QueueDriverInterface;
use YasserElgammal\Green\Queue\QueueManager;
use YasserElgammal\Green\Queue\QueueStatus;
use YasserElgammal\Green\Queue\Worker;

final class WorkerTest extends TestCase
{
    public function testItReturnsFalseWhenTheQueueIsEmpty(): void
    {
        [$worker, $driver] = $this->workerWith([]);

        self::assertFalse($worker->processNext('emails'));
        self::assertSame([], $driver->deleted);
    }

    public function testItHandlesAndDeletesASuccessfulJob(): void
    {
        WorkerSuccessJob::$handled = 0;
        $manager = new QueueManager([]);
        [$worker, $driver] = $this->workerWith([
            ['id' => 7, 'payload' => $manager->encode(new WorkerSuccessJob()), 'attempts' => 1],
        ]);

        self::assertTrue($worker->processNext('emails'));
        self::assertSame(1, WorkerSuccessJob::$handled);
        self::assertSame([['emails', 7]], $driver->deleted);
    }

    public function testItReleasesAFailedJobWhileAttemptsRemain(): void
    {
        $manager = new QueueManager([]);
        [$worker, $driver] = $this->workerWith([
            ['id' => 8, 'payload' => $manager->encode(new WorkerFailingJob()), 'attempts' => 1],
        ]);

        self::assertTrue($worker->processNext());
        self::assertSame([['default', 8, 12]], $driver->released);
        self::assertSame([], $driver->deleted);
    }

    public function testItDeletesAFailedJobAfterTheMaximumAttempts(): void
    {
        $manager = new QueueManager([]);
        [$worker, $driver] = $this->workerWith([
            ['id' => 9, 'payload' => $manager->encode(new WorkerFailingJob()), 'attempts' => 3],
        ]);

        self::assertTrue($worker->processNext());
        self::assertSame([['default', 9]], $driver->deleted);
        self::assertSame([], $driver->released);
    }

    public function testInvalidPayloadIsDeletedUsingSafeDefaults(): void
    {
        [$worker, $driver] = $this->workerWith([
            ['id' => 10, 'payload' => '{}', 'attempts' => 1],
        ]);

        self::assertTrue($worker->processNext());
        self::assertSame([['default', 10]], $driver->deleted);
    }

    public function testTerminalFailureEntersQuarantineWhenTheDriverSupportsIt(): void
    {
        $driver = new WorkerQuarantineDriver();
        $manager = new QueueManager([
            'default' => 'worker',
            'connections' => ['worker' => ['driver' => 'quarantine_fake']],
        ]);
        $manager->extend('quarantine_fake', fn (): QueueDriverInterface => $driver);
        $driver->jobs[] = [
            'id' => 21,
            'payload' => $manager->encode(new WorkerFailingJob()),
            'attempts' => 3,
        ];

        $pulse = (new Worker($manager))->pulse('critical');

        self::assertSame(QueueStatus::QUARANTINED, $pulse->status);
        self::assertSame(71, $pulse->quarantineId);
        self::assertSame('critical', $driver->isolated[0]['queue']);
        self::assertSame(WorkerFailingJob::class, $driver->isolated[0]['jobType']);
        self::assertSame('Job failed.', $driver->isolated[0]['error']->getMessage());
        self::assertSame([], $driver->deleted);
    }

    public function testItDoesNotExecuteAJobBeyondItsAttemptLimit(): void
    {
        WorkerSuccessJob::$handled = 0;
        $manager = new QueueManager([]);
        [$worker, $driver] = $this->workerWith([
            ['id' => 23, 'payload' => $manager->encode(new WorkerSuccessJob()), 'attempts' => 2],
        ]);

        self::assertSame(QueueStatus::DISCARDED, $worker->pulse()->status);
        self::assertSame(0, WorkerSuccessJob::$handled);
        self::assertSame([['default', 23]], $driver->deleted);
    }

    public function testAcknowledgementFailureIsNotMistakenForAJobFailure(): void
    {
        WorkerSuccessJob::$handled = 0;
        $driver = new WorkerAcknowledgementDriver();
        $manager = new QueueManager([
            'default' => 'worker',
            'connections' => ['worker' => ['driver' => 'ack_fake']],
        ]);
        $manager->extend('ack_fake', fn (): QueueDriverInterface => $driver);
        $driver->jobs[] = [
            'id' => 22,
            'payload' => $manager->encode(new WorkerSuccessJob()),
            'attempts' => 1,
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Acknowledgement storage unavailable.');

        try {
            (new Worker($manager))->pulse();
        } finally {
            self::assertSame(1, WorkerSuccessJob::$handled);
            self::assertSame([], $driver->released);
        }
    }

    private function workerWith(array $jobs): array
    {
        $driver = new WorkerQueueDriver($jobs);
        $manager = new QueueManager([
            'default' => 'worker',
            'connections' => ['worker' => ['driver' => 'worker_fake']],
        ]);
        $manager->extend('worker_fake', fn (): QueueDriverInterface => $driver);

        return [new Worker($manager), $driver];
    }
}

final class WorkerQueueDriver implements QueueDriverInterface
{
    public array $deleted = [];
    public array $released = [];
    public function __construct(private array $jobs) {}
    public function push(string $queue, string $payload, int $delay = 0): string|int { return 1; }
    public function pop(string $queue): ?array { return array_shift($this->jobs); }
    public function delete(string $queue, string|int $id): void { $this->deleted[] = [$queue, $id]; }
    public function release(string $queue, string|int $id, int $delay = 0): void { $this->released[] = [$queue, $id, $delay]; }
}

final class WorkerSuccessJob implements JobInterface
{
    public static int $handled = 0;
    public function handle(): void { self::$handled++; }
    public function maxAttempts(): int { return 1; }
    public function retryDelay(): int { return 0; }
}

final class WorkerFailingJob implements JobInterface
{
    public function handle(): void { throw new RuntimeException('Job failed.'); }
    public function maxAttempts(): int { return 3; }
    public function retryDelay(): int { return 12; }
}

final class WorkerQuarantineDriver implements QueueDriverInterface, QuarantineDriverInterface
{
    public array $jobs = [];
    public array $isolated = [];
    public array $deleted = [];

    public function push(string $queue, string $payload, int $delay = 0): string|int { return 1; }
    public function pop(string $queue): ?array { return array_shift($this->jobs); }
    public function delete(string $queue, string|int $id): void { $this->deleted[] = [$queue, $id]; }
    public function release(string $queue, string|int $id, int $delay = 0): void {}
    public function quarantine(string $queue, array $job, \Throwable $error, string $jobType): string|int
    {
        $this->isolated[] = compact('queue', 'job', 'error', 'jobType');
        return 71;
    }
    public function quarantined(?string $queue = null, int $limit = 50): array { return []; }
    public function revive(string|int $id, ?string $queue = null): string|int { return 1; }
    public function discardQuarantined(string|int $id): bool { return true; }
}

final class WorkerAcknowledgementDriver implements QueueDriverInterface
{
    public array $jobs = [];
    public array $released = [];

    public function push(string $queue, string $payload, int $delay = 0): string|int { return 1; }
    public function pop(string $queue): ?array { return array_shift($this->jobs); }
    public function delete(string $queue, string|int $id): void
    {
        throw new RuntimeException('Acknowledgement storage unavailable.');
    }
    public function release(string $queue, string|int $id, int $delay = 0): void
    {
        $this->released[] = [$queue, $id, $delay];
    }
}
