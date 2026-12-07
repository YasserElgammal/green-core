<?php

declare(strict_types=1);

namespace YasserElgammal\Green\Queue;

final readonly class QuarantineRecord
{
    public function __construct(
        public string|int $id,
        public string $queue,
        public string|int $originalId,
        public string $jobType,
        public int $attempts,
        public string $errorType,
        public string $errorMessage,
        public string $fingerprint,
        public string $quarantinedAt,
    ) {
    }
}
