<?php

declare(strict_types=1);

namespace YasserElgammal\Green\Tests\Queue;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use YasserElgammal\Green\Queue\LeaseLostException;
use YasserElgammal\Green\Queue\Drivers\DatabaseDriver;

final class DatabaseDriverTest extends TestCase
{
    private Connection $connection;
    private DatabaseDriver $driver;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement(
            'CREATE TABLE queue_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, queue VARCHAR(255), payload TEXT, attempts INTEGER, available_at DATETIME, reserved_at DATETIME NULL, created_at DATETIME)'
        );
        $this->connection->executeStatement(
            'CREATE TABLE queue_quarantine (id INTEGER PRIMARY KEY AUTOINCREMENT, queue VARCHAR(255), original_id VARCHAR(255), payload TEXT, job_type VARCHAR(512), attempts INTEGER, error_type VARCHAR(512), error_message TEXT, fingerprint VARCHAR(64), quarantined_at DATETIME)'
        );
        $this->driver = new DatabaseDriver($this->connection, 'queue_jobs');
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testPushAndPopReserveTheOldestAvailableJob(): void
    {
        $firstId = $this->driver->push('emails', 'first');
        $this->driver->push('emails', 'second');
        $this->driver->push('other', 'other');

        $job = $this->driver->pop('emails');

        self::assertSame($firstId, (int) $job['id']);
        self::assertSame('first', $job['payload']);
        self::assertSame(1, $job['attempts']);
        self::assertNull($this->driver->pop('missing'));
        self::assertSame(1, (int) $this->connection->fetchOne(
            'SELECT attempts FROM queue_jobs WHERE id = ?', [$firstId]
        ));
    }

    public function testDelayedAndReservedJobsAreNotAvailable(): void
    {
        $this->driver->push('default', 'delayed', 3600);
        $id = $this->driver->push('default', 'reserved');
        self::assertNotNull($this->driver->pop('default'));

        self::assertNull($this->driver->pop('default'));
        self::assertNotNull($this->connection->fetchOne(
            'SELECT reserved_at FROM queue_jobs WHERE id = ?', [$id]
        ));
    }

    public function testItDoesNotReturnAJobWhenTheReservationUpdatesNoRows(): void
    {
        $this->driver->push('default', 'payload');
        $this->connection->executeStatement(
            'CREATE TRIGGER ignore_claim BEFORE UPDATE ON queue_jobs BEGIN SELECT RAISE(IGNORE); END'
        );

        self::assertNull($this->driver->pop('default'));
    }

    public function testReleaseMakesAJobAvailableAgainAndDeleteRemovesIt(): void
    {
        $id = $this->driver->push('default', 'payload');
        self::assertNotNull($this->driver->pop('default'));

        $this->driver->release('default', $id);
        $retried = $this->driver->pop('default');

        self::assertSame(2, $retried['attempts']);
        $this->driver->delete('default', $id);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM queue_jobs'));
    }

    public function testExpiredLeaseMakesACrashedJobAvailableAgain(): void
    {
        $id = $this->driver->push('default', 'payload');
        self::assertNotNull($this->driver->pop('default'));
        $this->connection->update('queue_jobs', [
            'reserved_at' => date('Y-m-d H:i:s', time() - 120),
        ], ['id' => $id]);

        $reclaimed = (new DatabaseDriver($this->connection, 'queue_jobs', 'queue_quarantine', 30))->pop('default');

        self::assertSame($id, (int) $reclaimed['id']);
        self::assertSame(2, $reclaimed['attempts']);
    }

    public function testOldReservationCannotChangeAReclaimedJob(): void
    {
        $id = $this->driver->push('default', 'payload');
        $old = $this->driver->pop('default');
        self::assertNotNull($old);
        $this->connection->update('queue_jobs', ['reserved_at' => '2000-01-01 00:00:00'], ['id' => $id]);
        $current = $this->driver->pop('default');
        self::assertNotNull($current);

        foreach ([
            fn () => $this->driver->delete('default', $id, $old['attempts']),
            fn () => $this->driver->release('default', $id, 0, $old['attempts']),
            fn () => $this->driver->quarantine('default', $old, new RuntimeException('failed'), 'Job'),
        ] as $change) {
            try {
                $change();
                self::fail('A stale reservation must not change the current job.');
            } catch (LeaseLostException) {
                self::assertSame($current['attempts'], (int) $this->connection->fetchOne(
                    'SELECT attempts FROM queue_jobs WHERE id = ? AND reserved_at IS NOT NULL', [$id],
                ));
            }
        }

        self::assertSame([], $this->driver->quarantined());
        $this->driver->delete('default', $id, $current['attempts']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM queue_jobs'));
    }

    public function testRevivalRequiresConsumingTheQuarantineRecord(): void
    {
        $this->driver->push('default', 'payload');
        $claim = $this->driver->pop('default');
        self::assertNotNull($claim);
        $id = $this->driver->quarantine('default', $claim, new RuntimeException('failed'), 'Job');
        $this->connection->executeStatement(
            'CREATE TRIGGER ignore_consume BEFORE DELETE ON queue_quarantine BEGIN SELECT RAISE(IGNORE); END',
        );

        $this->expectExceptionMessage('is no longer available');
        try {
            $this->driver->revive($id);
        } finally {
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM queue_jobs'));
            self::assertCount(1, $this->driver->quarantined());
        }
    }

    public function testItQuarantinesAndRevivesAJobAtomically(): void
    {
        $id = $this->driver->push('emails', 'encoded-payload');
        $raw = $this->driver->pop('emails');

        $quarantineId = $this->driver->quarantine(
            'emails',
            $raw,
            new RuntimeException('SMTP refused the message.'),
            'App\\Jobs\\SendEmail',
        );

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM queue_jobs'));
        $records = $this->driver->quarantined('emails');
        self::assertCount(1, $records);
        self::assertSame('App\\Jobs\\SendEmail', $records[0]->jobType);
        self::assertSame('SMTP refused the message.', $records[0]->errorMessage);
        self::assertSame(64, strlen($records[0]->fingerprint));

        $liveId = $this->driver->revive($quarantineId, 'priority');

        self::assertNotSame($id, $liveId);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM queue_quarantine'));
        self::assertSame('priority', $this->connection->fetchOne('SELECT queue FROM queue_jobs WHERE id = ?', [$liveId]));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT attempts FROM queue_jobs WHERE id = ?', [$liveId]));
    }
}
