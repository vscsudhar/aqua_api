<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('daily_other_transactions')) {
            Schema::table('daily_other_transactions', function (Blueprint $table) {
                try {
                    $table->dropUnique('daily_other_transactions_transaction_date_unique');
                } catch (\Throwable $e) {
                    // Index may already be dropped or named differently
                }

                if (Schema::hasColumn('daily_other_transactions', 'company_id')) {
                    try {
                        $table->unique(['company_id', 'transaction_date'], 'daily_other_transactions_company_date_unique');
                    } catch (\Throwable $e) {
                        // Index may already exist
                    }
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('daily_other_transactions')) {
            Schema::table('daily_other_transactions', function (Blueprint $table) {
                try {
                    $table->dropUnique('daily_other_transactions_company_date_unique');
                } catch (\Throwable $e) {
                }
            });
        }
    }
};
