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
        Schema::create('inventory_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->char('movement_key', 64);
            $table->string('movement_type', 48)->index();
            $table->string('ownership_type', 32)->index();
            $table->unsignedTinyInteger('karat');
            $table->unsignedBigInteger('weight_mg');
            $table->unsignedBigInteger('gold_item_id')->nullable();
            $table->unsignedBigInteger('scrap_lot_id')->nullable();
            $table->string('from_location_type', 32)->nullable();
            $table->unsignedBigInteger('from_branch_id')->nullable();
            $table->string('to_location_type', 32)->nullable();
            $table->unsignedBigInteger('to_branch_id')->nullable();
            $table->string('source_type', 120);
            $table->unsignedBigInteger('source_id');
            $table->foreignId('actor_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['shop_id', 'movement_key'], 'im_shop_movement_key_unique');
            $table->index(['shop_id', 'source_type', 'source_id'], 'im_shop_source_idx');
            $table->index(['shop_id', 'created_at'], 'im_shop_created_idx');

            $table->foreign(['shop_id', 'gold_item_id'], 'im_same_shop_gold_item_fk')
                ->references(['shop_id', 'id'])
                ->on('gold_items')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'scrap_lot_id'], 'im_same_shop_scrap_lot_fk')
                ->references(['shop_id', 'id'])
                ->on('scrap_gold_lots')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'from_branch_id'], 'im_same_shop_from_branch_fk')
                ->references(['shop_id', 'id'])
                ->on('branches')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'to_branch_id'], 'im_same_shop_to_branch_fk')
                ->references(['shop_id', 'id'])
                ->on('branches')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_movements');
    }
};
