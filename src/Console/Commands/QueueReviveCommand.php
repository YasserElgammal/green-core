<?php

declare(strict_types=1);

namespace YasserElgammal\Green\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Throwable;
use YasserElgammal\Green\Queue\Contracts\QuarantineDriverInterface;
use YasserElgammal\Green\Queue\QueueManager;

#[AsCommand(
    name: 'queue:revive',
    description: 'Return an isolated job to the live queue',
)]
final class QueueReviveCommand extends BaseCommand
{
    public function __construct(private readonly QueueManager $queues)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('id', InputArgument::REQUIRED, 'Quarantine record ID')
            ->addOption('connection', null, InputOption::VALUE_OPTIONAL, 'Queue connection to use')
            ->addOption('queue', null, InputOption::VALUE_OPTIONAL, 'Move the job to another queue');
    }

    protected function handle(): int
    {
        $id = (string) $this->argument('id');
        if ($id === '') {
            $this->error('A quarantine record ID is required.');
            return self::INVALID;
        }

        try {
            $driver = $this->queues->connection($this->stringOption('connection'));
            if (!$driver instanceof QuarantineDriverInterface) {
                $this->error('This queue connection does not support Green Queue Quarantine.');
                return self::FAILURE;
            }

            $newId = $driver->revive($id, $this->stringOption('queue'));
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());
            return self::FAILURE;
        }

        $this->success("Job [{$id}] revived as live job [{$newId}].");
        return self::SUCCESS;
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);
        return is_string($value) && $value !== '' ? $value : null;
    }
}
