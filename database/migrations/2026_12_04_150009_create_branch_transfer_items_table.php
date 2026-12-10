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
        Schema::create('branch_transfer_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('branch_transfer_id');
            $table->unsignedBigInteger('gold_item_id');
            $table->unsignedBigInteger('weight_mg');
            $table->string('status', 32)->index();
            $table->foreignId('accepted_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'id'], 'bti_shop_id_id_unique');
            $table->unique(['branch_transfer_id', 'gold_item_id'], 'bti_transfer_item_unique');

            $table->foreign(['shop_id', 'branch_transfer_id'], 'bti_same_shop_transfer_fk')
                ->references(['shop_id', 'id'])
                ->on('branch_transfers')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'gold_item_id'], 'bti_same_shop_gold_item_fk')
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
        Schema::dropIfExists('branch_transfer_items');
    }
};
