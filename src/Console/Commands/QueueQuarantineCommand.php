<?php

declare(strict_types=1);

namespace YasserElgammal\Green\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputOption;
use Throwable;
use YasserElgammal\Green\Queue\Contracts\QuarantineDriverInterface;
use YasserElgammal\Green\Queue\QueueManager;

#[AsCommand(
    name: 'queue:quarantine',
    description: 'Inspect jobs isolated by Green Queue',
)]
final class QueueQuarantineCommand extends BaseCommand
{
    public function __construct(private readonly QueueManager $queues)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('connection', null, InputOption::VALUE_OPTIONAL, 'Queue connection to inspect')
            ->addOption('queue', null, InputOption::VALUE_OPTIONAL, 'Only show one queue')
            ->addOption('limit', null, InputOption::VALUE_OPTIONAL, 'Maximum records to show', '50');
    }

    protected function handle(): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 500) {
            $this->error('The --limit option must be between 1 and 500.');
            return self::INVALID;
        }

        try {
            $driver = $this->queues->connection($this->stringOption('connection'));
            if (!$driver instanceof QuarantineDriverInterface) {
                $this->error('This queue connection does not support Green Queue Quarantine.');
                return self::FAILURE;
            }

            $records = $driver->quarantined($this->stringOption('queue'), $limit);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());
            return self::FAILURE;
        }

        if ($records === []) {
            $this->info('Quarantine is clear.');
            return self::SUCCESS;
        }

        $this->io->table(
            ['ID', 'Queue', 'Job', 'Tries', 'Error', 'Fingerprint', 'Isolated at'],
            array_map(static fn ($record): array => [
                $record->id,
                $record->queue,
                $record->jobType,
                $record->attempts,
                $record->errorType . ': ' . $record->errorMessage,
                substr($record->fingerprint, 0, 12),
                $record->quarantinedAt,
            ], $records),
        );

        return self::SUCCESS;
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);
        return is_string($value) && $value !== '' ? $value : null;
    }
}
