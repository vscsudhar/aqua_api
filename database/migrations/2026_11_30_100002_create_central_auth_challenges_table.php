<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('central_auth_challenges')) {
            Schema::create('central_auth_challenges', function (Blueprint $table): void {
                $table->id();
                $table->string('type', 20); // selection | exchange
                $table->string('token_hash', 64)->unique();
                $table->foreignId('user_id')
                    ->constrained('users')
                    ->cascadeOnDelete();
                $table->foreignId('company_id')
                    ->nullable()
                    ->constrained('companies')
                    ->cascadeOnDelete();
                $table->string('selected_app', 20)->nullable();
                $table->string('device_name', 100)->nullable();
                $table->timestamp('expires_at')->index();
                $table->timestamp('consumed_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('central_auth_challenges');
    }
};
