<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('companies', 'app_access')) {
            Schema::table('companies', function (Blueprint $table): void {
                $table->string('app_access', 20)
                    ->default('aqua')
                    ->after('status')
                    ->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('companies', 'app_access')) {
            Schema::table('companies', function (Blueprint $table): void {
                $table->dropIndex(['app_access']);
                $table->dropColumn('app_access');
            });
        }
    }
};
