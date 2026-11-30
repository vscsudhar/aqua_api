<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sync_outbox_events')) {
            Schema::create('sync_outbox_events', function (Blueprint $table): void {
                $table->id();
                $table->string('event_id', 64)->unique();
                $table->string('event_type', 100)->index();
                $table->string('endpoint_path', 255);
                $table->string('aggregate_type', 50)->nullable()->index();
                $table->unsignedBigInteger('aggregate_id')->nullable()->index();
                $table->json('payload');
                $table->string('payload_hash', 64);
                $table->boolean('is_strict_blocking')->default(false);
                $table->string('status', 20)->default('pending')->index();
                $table->unsignedInteger('attempt_count')->default(0);
                $table->unsignedInteger('max_attempts')->default(5);
                $table->timestamp('next_retry_at')->nullable()->index();
                $table->unsignedSmallInteger('last_http_status')->nullable();
                $table->string('last_error', 500)->nullable();
                $table->timestamp('delivered_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_outbox_events');
    }
};
