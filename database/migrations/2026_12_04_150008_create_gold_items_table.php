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
        Schema::create('gold_items', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->string('code', 64);
            $table->string('name', 150);
            $table->unsignedTinyInteger('karat');
            $table->unsignedBigInteger('weight_mg');
            $table->unsignedBigInteger('price_piasters')->nullable();
            $table->string('ownership_type', 32)->index();
            $table->string('status', 40)->index();
            $table->string('location_type', 32)->index();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('in_transit_transfer_id')->nullable();
            $table->unsignedBigInteger('source_scrap_lot_id')->nullable();
            $table->unsignedBigInteger('workshop_order_id')->nullable();
            $table->unsignedBigInteger('workshop_receipt_id')->nullable();
            $table->unsignedBigInteger('consignment_receipt_id')->nullable();
            $table->unsignedBigInteger('merchant_id')->nullable()->index();
            $table->string('merchant_code', 64)->nullable();
            $table->string('merchant_name', 150)->nullable();
            $table->string('consignment_settlement_status', 32)->nullable();
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['shop_id', 'id'], 'gold_items_shop_id_id_unique');
            $table->unique(['shop_id', 'code'], 'gold_items_shop_id_code_unique');
            $table->index(['shop_id', 'status', 'location_type', 'branch_id'], 'gold_items_location_lookup_idx');

            $table->foreign(['shop_id', 'branch_id'], 'gi_same_shop_branch_fk')
                ->references(['shop_id', 'id'])
                ->on('branches')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'in_transit_transfer_id'], 'gi_same_shop_transfer_fk')
                ->references(['shop_id', 'id'])
                ->on('branch_transfers')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'source_scrap_lot_id'], 'gi_same_shop_scrap_lot_fk')
                ->references(['shop_id', 'id'])
                ->on('scrap_gold_lots')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'workshop_order_id'], 'gi_same_shop_wo_fk')
                ->references(['shop_id', 'id'])
                ->on('workshop_orders')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'workshop_receipt_id'], 'gi_same_shop_wr_fk')
                ->references(['shop_id', 'id'])
                ->on('workshop_receipts')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'consignment_receipt_id'], 'gi_same_shop_cr_fk')
                ->references(['shop_id', 'id'])
                ->on('consignment_receipts')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('gold_items');
    }
};
