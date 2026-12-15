<?php

declare(strict_types=1);

namespace YasserElgammal\Green\Queue\Migrations;

use YasserElgammal\Green\Database\Migrations\Migration;
use YasserElgammal\Green\Database\Schema\Schema;

final class CreateQueueQuarantineTable extends Migration
{
    public function up(): void
    {
        Schema::create('queue_quarantine', function ($table): void {
            $table->id();
            $table->string('queue', 255);
            $table->string('original_id', 255);
            $table->text('payload');
            $table->string('job_type', 512);
            $table->integer('attempts');
            $table->string('error_type', 512);
            $table->text('error_message');
            $table->string('fingerprint', 64);
            $table->timestamp('quarantined_at');
            $table->index(['queue', 'quarantined_at']);
            $table->index('fingerprint');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('queue_quarantine');
    }
}
