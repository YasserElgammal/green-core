<?php
declare(strict_types=1);

namespace YasserElgammal\Green\Queue\Drivers;

use Doctrine\DBAL\Connection;
use RuntimeException;
use Throwable;
use YasserElgammal\Green\Queue\Contracts\QuarantineDriverInterface;
use YasserElgammal\Green\Queue\Contracts\LeasedQueueDriverInterface;
use YasserElgammal\Green\Queue\LeaseLostException;
use YasserElgammal\Green\Queue\QuarantineRecord;

final class DatabaseDriver implements LeasedQueueDriverInterface, QuarantineDriverInterface
{
    public function __construct(
        private readonly Connection $connection,
        private readonly string $table,
        private readonly string $quarantineTable = 'queue_quarantine',
        private readonly int $leaseSeconds = 90,
    ) {}

    public function push(string $queue, string $payload, int $delay = 0): string|int
    {
        $now = date('Y-m-d H:i:s');
        $availableAt = date('Y-m-d H:i:s', time() + $delay);
        
        $this->connection->insert($this->table, [
            'queue' => $queue,
            'payload' => $payload,
            'attempts' => 0,
            'available_at' => $availableAt,
            'created_at' => $now,
        ]);
        
        return (int) $this->connection->lastInsertId();
    }

    public function pop(string $queue): ?array
    {
        return $this->connection->transactional(function (Connection $conn) use ($queue) {
            $now = date('Y-m-d H:i:s');
            $expiredLease = date('Y-m-d H:i:s', time() - max(1, $this->leaseSeconds));
            $availableReservation = '(reserved_at IS NULL OR reserved_at <= :expired_lease)';
            
            $query = $conn->createQueryBuilder()
                ->select('*')
                ->from($this->table)
                ->where('queue = :queue')
                ->andWhere('available_at <= :now')
                ->andWhere($availableReservation)
                ->orderBy('id', 'ASC')
                ->setMaxResults(1)
                ->setParameters([
                    'queue' => $queue,
                    'now' => $now,
                    'expired_lease' => $expiredLease,
                ]);

            $job = $query->executeQuery()->fetchAssociative();

            if (!$job) {
                return null;
            }

            // Mark as reserved and increment attempts
            $claimed = $conn->createQueryBuilder()
                ->update($this->table)
                ->set('reserved_at', ':reserved')
                ->set('attempts', 'attempts + 1')
                ->where('id = :id')
                ->andWhere('queue = :queue')
                ->andWhere('attempts = :attempts')
                ->andWhere('available_at <= :now')
                ->andWhere($availableReservation)
                ->setParameters([
                    'reserved' => $now,
                    'id' => $job['id'],
                    'queue' => $queue,
                    'attempts' => $job['attempts'],
                    'now' => $now,
                    'expired_lease' => $expiredLease,
                ])
                ->executeStatement();

            if ((int) $claimed !== 1) {
                return null;
            }

            return [
                'id' => $job['id'],
                'payload' => $job['payload'],
                'attempts' => (int) $job['attempts'] + 1,
            ];
        });
    }

    public function delete(string $queue, string|int $id, ?int $attempt = null): void
    {
        $criteria = ['id' => $id, 'queue' => $queue];
        if ($attempt === null) {
            $this->connection->delete($this->table, $criteria);
            return;
        }

        $deleted = $this->connection->createQueryBuilder()
            ->delete($this->table)
            ->where('id = :id AND queue = :queue AND attempts = :attempt AND reserved_at IS NOT NULL')
            ->setParameters($criteria + ['attempt' => $attempt])
            ->executeStatement();
        $this->assertLeaseChanged((int) $deleted, $id);
    }

    public function release(string $queue, string|int $id, int $delay = 0, ?int $attempt = null): void
    {
        $availableAt = date('Y-m-d H:i:s', time() + $delay);

        if ($attempt !== null) {
            $updated = $this->connection->createQueryBuilder()
                ->update($this->table)
                ->set('reserved_at', 'NULL')
                ->set('available_at', ':available')
                ->where('id = :id AND queue = :queue AND attempts = :attempt AND reserved_at IS NOT NULL')
                ->setParameters(['id' => $id, 'queue' => $queue, 'attempt' => $attempt, 'available' => $availableAt])
                ->executeStatement();
            $this->assertLeaseChanged((int) $updated, $id);
            return;
        }
        
        $this->connection->update(
            $this->table,
            [
                'reserved_at' => null,
                'available_at' => $availableAt,
            ],
            ['id' => $id, 'queue' => $queue]
        );
    }

    public function quarantine(string $queue, array $job, Throwable $error, string $jobType): string|int
    {
        return $this->connection->transactional(function (Connection $conn) use ($queue, $job, $error, $jobType): string|int {
            $this->delete($queue, $job['id'], $job['attempts']);

            $message = substr($error->getMessage(), 0, 4000);
            $fingerprint = hash('sha256', implode('|', [
                $jobType,
                $error::class,
                $error->getMessage(),
                $error->getFile(),
                (string) $error->getLine(),
            ]));

            $conn->insert($this->quarantineTable, [
                'queue' => $queue,
                'original_id' => (string) $job['id'],
                'payload' => $job['payload'],
                'job_type' => $jobType,
                'attempts' => $job['attempts'],
                'error_type' => $error::class,
                'error_message' => $message,
                'fingerprint' => $fingerprint,
                'quarantined_at' => date('Y-m-d H:i:s'),
            ]);

            return (int) $conn->lastInsertId();
        });
    }

    public function quarantined(?string $queue = null, int $limit = 50): array
    {
        $builder = $this->connection->createQueryBuilder()
            ->select('id', 'queue', 'original_id', 'job_type', 'attempts', 'error_type', 'error_message', 'fingerprint', 'quarantined_at')
            ->from($this->quarantineTable)
            ->orderBy('id', 'DESC')
            ->setMaxResults(max(1, min(500, $limit)));

        if ($queue !== null) {
            $builder->where('queue = :queue')->setParameter('queue', $queue);
        }

        return array_map(
            static fn (array $row): QuarantineRecord => new QuarantineRecord(
                id: $row['id'],
                queue: $row['queue'],
                originalId: $row['original_id'],
                jobType: $row['job_type'],
                attempts: (int) $row['attempts'],
                errorType: $row['error_type'],
                errorMessage: $row['error_message'],
                fingerprint: $row['fingerprint'],
                quarantinedAt: $row['quarantined_at'],
            ),
            $builder->executeQuery()->fetchAllAssociative(),
        );
    }

    public function revive(string|int $id, ?string $queue = null): string|int
    {
        return $this->connection->transactional(function (Connection $conn) use ($id, $queue): string|int {
            $record = $conn->createQueryBuilder()
                ->select('*')
                ->from($this->quarantineTable)
                ->where('id = :id')
                ->setParameter('id', $id)
                ->executeQuery()
                ->fetchAssociative();

            if ($record === false || $conn->delete($this->quarantineTable, ['id' => $id]) !== 1) {
                throw new RuntimeException("Quarantined job [{$id}] is no longer available.");
            }

            $conn->insert($this->table, [
                'queue' => $queue ?? $record['queue'],
                'payload' => $record['payload'],
                'attempts' => 0,
                'available_at' => date('Y-m-d H:i:s'),
                'reserved_at' => null,
                'created_at' => date('Y-m-d H:i:s'),
            ]);

            return (int) $conn->lastInsertId();
        });
    }

    public function discardQuarantined(string|int $id): bool
    {
        return $this->connection->delete($this->quarantineTable, ['id' => $id]) === 1;
    }

    private function assertLeaseChanged(int $affected, string|int $id): void
    {
        if ($affected !== 1) {
            throw new LeaseLostException("The reservation for queue job [{$id}] is no longer active.");
        }
    }
}
