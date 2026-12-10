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
        Schema::create('invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('invoice_id');
            $table->unsignedBigInteger('gold_item_id');
            $table->string('item_code', 64);
            $table->string('item_name', 150);
            $table->unsignedTinyInteger('karat');
            $table->unsignedBigInteger('weight_mg');
            $table->string('ownership_type', 32);
            $table->unsignedBigInteger('unit_price_piasters');
            $table->unsignedBigInteger('line_total_piasters');
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['shop_id', 'gold_item_id'], 'invoice_items_shop_gold_item_unique');
            $table->unique(['shop_id', 'invoice_id', 'gold_item_id'], 'invoice_items_shop_invoice_item_unique');

            $table->foreign(['shop_id', 'invoice_id'], 'ii_same_shop_invoice_fk')
                ->references(['shop_id', 'id'])
                ->on('invoices')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'gold_item_id'], 'ii_same_shop_gold_item_fk')
                ->references(['shop_id', 'id'])
                ->on('gold_items')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('invoice_items');
    }
};
