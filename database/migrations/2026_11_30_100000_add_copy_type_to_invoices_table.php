<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('invoices') && ! Schema::hasColumn('invoices', 'copy_type')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->string('copy_type', 40)
                    ->nullable()
                    ->default('original')
                    ->after('invoice_type');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('invoices') && Schema::hasColumn('invoices', 'copy_type')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->dropColumn('copy_type');
            });
        }
    }
};
