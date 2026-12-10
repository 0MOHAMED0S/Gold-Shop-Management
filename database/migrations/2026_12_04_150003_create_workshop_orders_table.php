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
        Schema::create('workshop_orders', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('scrap_lot_id');
            $table->string('order_number', 64);
            $table->string('workshop_name', 150);
            $table->unsignedTinyInteger('karat');
            $table->unsignedBigInteger('sent_weight_mg');
            $table->unsignedBigInteger('allowed_wastage_mg');
            $table->string('status', 40)->index();
            $table->foreignId('dispatched_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('dispatched_at');
            $table->timestamp('completed_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'id'], 'workshop_orders_shop_id_id_unique');
            $table->unique(['shop_id', 'order_number'], 'workshop_orders_shop_number_unique');

            $table->foreign(['shop_id', 'branch_id'], 'wo_same_shop_branch_fk')
                ->references(['shop_id', 'id'])
                ->on('branches')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'scrap_lot_id'], 'wo_same_shop_scrap_lot_fk')
                ->references(['shop_id', 'id'])
                ->on('scrap_gold_lots')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('workshop_orders');
    }
};
