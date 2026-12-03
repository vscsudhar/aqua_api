<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('daily_other_transactions')) {
            $hasGlobalUnique = Schema::hasIndex('daily_other_transactions', 'daily_other_transactions_transaction_date_unique');
            $hasCompanyDateUnique = Schema::hasIndex('daily_other_transactions', 'daily_other_transactions_company_date_unique');
            $hasCompanyDateIdx = Schema::hasIndex('daily_other_transactions', 'daily_other_transactions_company_date_idx');
            $hasCompanyCol = Schema::hasColumn('daily_other_transactions', 'company_id');

            Schema::table('daily_other_transactions', function (Blueprint $table) use ($hasGlobalUnique, $hasCompanyDateUnique, $hasCompanyDateIdx, $hasCompanyCol) {
                if ($hasGlobalUnique) {
                    $table->dropUnique('daily_other_transactions_transaction_date_unique');
                }
                if ($hasCompanyDateUnique) {
                    $table->dropUnique('daily_other_transactions_company_date_unique');
                }
                if ($hasCompanyCol && ! $hasCompanyDateIdx) {
                    $table->index(['company_id', 'transaction_date'], 'daily_other_transactions_company_date_idx');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('daily_other_transactions')) {
            $hasCompanyDateIdx = Schema::hasIndex('daily_other_transactions', 'daily_other_transactions_company_date_idx');
            Schema::table('daily_other_transactions', function (Blueprint $table) use ($hasCompanyDateIdx) {
                if ($hasCompanyDateIdx) {
                    $table->dropIndex('daily_other_transactions_company_date_idx');
                }
            });
        }
    }
};
