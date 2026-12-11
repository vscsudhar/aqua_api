<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bottle_other_entries', function (Blueprint $table) {
            $table->unsignedBigInteger('product_id')->nullable()->change();
        });

        Schema::create('bottle_other_entry_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bottle_other_entry_id')
                ->constrained('bottle_other_entries')
                ->cascadeOnDelete();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->integer('quantity');
            $table->decimal('amount', 12, 2)->default(0);
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['bottle_other_entry_id', 'product_id'], 'boei_entry_product_idx');
            $table->index(['company_id', 'product_id'], 'boei_company_product_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bottle_other_entry_items');

        Schema::table('bottle_other_entries', function (Blueprint $table) {
            $table->unsignedBigInteger('product_id')->nullable(false)->change();
        });
    }
};
