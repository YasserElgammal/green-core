<?php

declare(strict_types=1);

namespace YasserElgammal\Green\Tests\Console;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;
use YasserElgammal\Green\Console\Commands\QueueQuarantineCommand;
use YasserElgammal\Green\Console\Commands\QueueReviveCommand;
use YasserElgammal\Green\Queue\Contracts\QuarantineDriverInterface;
use YasserElgammal\Green\Queue\Contracts\QueueDriverInterface;
use YasserElgammal\Green\Queue\QueueManager;
use YasserElgammal\Green\Queue\QuarantineRecord;

final class QueueQuarantineCommandsTest extends TestCase
{
    public function testItDisplaysGreenQueueQuarantineRecords(): void
    {
        [$manager, $driver] = $this->queue();
        $driver->records[] = new QuarantineRecord(
            14,
            'emails',
            9,
            'App\\Jobs\\SendEmail',
            3,
            'RuntimeException',
            'SMTP refused the message.',
            str_repeat('a', 64),
            '2026-12-06 20:00:00',
        );
        $tester = new CommandTester(new QueueQuarantineCommand($manager));

        $status = $tester->execute(['--connection' => 'green', '--queue' => 'emails']);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('App\\Jobs\\SendEmail', $tester->getDisplay());
        self::assertStringContainsString('SMTP refused the message.', $tester->getDisplay());
        self::assertSame('emails', $driver->filterQueue);
    }

    public function testItRevivesAQuarantinedJobIntoASelectedQueue(): void
    {
        [$manager, $driver] = $this->queue();
        $tester = new CommandTester(new QueueReviveCommand($manager));

        $status = $tester->execute([
            'id' => '14',
            '--connection' => 'green',
            '--queue' => 'priority',
        ]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame(['14', 'priority'], $driver->revived);
        self::assertStringContainsString('live job [81]', $tester->getDisplay());
    }

    /** @return array{QueueManager, ConsoleQuarantineDriver} */
    private function queue(): array
    {
        $driver = new ConsoleQuarantineDriver();
        $manager = new QueueManager([
            'default' => 'green',
            'connections' => ['green' => ['driver' => 'console_quarantine']],
        ]);
        $manager->extend('console_quarantine', fn (): QueueDriverInterface => $driver);

        return [$manager, $driver];
    }
}

final class ConsoleQuarantineDriver implements QueueDriverInterface, QuarantineDriverInterface
{
    /** @var list<QuarantineRecord> */
    public array $records = [];
    public ?string $filterQueue = null;
    public array $revived = [];

    public function push(string $queue, string $payload, int $delay = 0): string|int { return 1; }
    public function pop(string $queue): ?array { return null; }
    public function delete(string $queue, string|int $id): void
    {
        // This test double only records quarantine inspection and revival calls.
    }

    public function release(string $queue, string|int $id, int $delay = 0): void
    {
        // Console quarantine tests do not process live jobs or schedule retries.
    }
    public function quarantine(string $queue, array $job, Throwable $error, string $jobType): string|int { return 1; }
    public function quarantined(?string $queue = null, int $limit = 50): array
    {
        $this->filterQueue = $queue;
        return $this->records;
    }
    public function revive(string|int $id, ?string $queue = null): string|int
    {
        $this->revived = [$id, $queue];
        return 81;
    }
    public function discardQuarantined(string|int $id): bool { return true; }
}
