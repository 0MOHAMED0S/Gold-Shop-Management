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
        Schema::create('scrap_gold_lots', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('lot_code', 64);
            $table->unsignedTinyInteger('karat');
            $table->unsignedBigInteger('initial_weight_mg');
            $table->unsignedBigInteger('available_weight_mg');
            $table->unsignedBigInteger('in_workshop_weight_mg')->default(0);
            $table->string('ownership_type', 32)->default('shop_owned');
            $table->string('status', 32)->default('available')->index();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['shop_id', 'id'], 'scrap_lots_shop_id_id_unique');
            $table->unique(['shop_id', 'lot_code'], 'scrap_lots_shop_id_code_unique');

            $table->foreign(['shop_id', 'branch_id'], 'scrap_lots_same_shop_branch_fk')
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
        Schema::dropIfExists('scrap_gold_lots');
    }
};
