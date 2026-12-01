<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('dealer_payments')) {
            Schema::table('dealer_payments', function (Blueprint $table) {
                if (! Schema::hasColumn('dealer_payments', 'extra_amount')) {
                    $table->decimal('extra_amount', 12, 2)->default(0.00)->after('amount');
                }
                if (! Schema::hasColumn('dealer_payments', 'extra_amount_category')) {
                    $table->string('extra_amount_category', 30)->nullable()->after('extra_amount');
                }
                if (! Schema::hasColumn('dealer_payments', 'ledger_adjustment_status')) {
                    $table->string('ledger_adjustment_status', 30)->default('none')->after('extra_amount_category');
                }
                if (! Schema::hasColumn('dealer_payments', 'bottle_other_entry_id')) {
                    $table->unsignedBigInteger('bottle_other_entry_id')->nullable()->after('ledger_adjustment_status');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('dealer_payments')) {
            Schema::table('dealer_payments', function (Blueprint $table) {
                $cols = [];
                foreach (['extra_amount', 'extra_amount_category', 'ledger_adjustment_status', 'bottle_other_entry_id'] as $col) {
                    if (Schema::hasColumn('dealer_payments', $col)) {
                        $cols[] = $col;
                    }
                }
                if (! empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
