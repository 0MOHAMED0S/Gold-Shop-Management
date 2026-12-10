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
        Schema::create('treasury_movements', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('treasury_id');
            $table->char('movement_key', 64);
            $table->string('movement_type', 48)->index();
            $table->string('direction', 16)->index();
            $table->bigInteger('amount_piasters');
            $table->bigInteger('balance_before_piasters');
            $table->bigInteger('balance_after_piasters');
            $table->string('source_type', 120);
            $table->unsignedBigInteger('source_id');
            $table->foreignId('actor_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['shop_id', 'movement_key'], 'tm_shop_movement_key_unique');
            $table->index(['shop_id', 'treasury_id', 'created_at'], 'tm_shop_treasury_created_idx');
            $table->index(['shop_id', 'source_type', 'source_id'], 'tm_shop_source_idx');

            $table->foreign(['shop_id', 'branch_id'], 'tm_same_shop_branch_fk')
                ->references(['shop_id', 'id'])
                ->on('branches')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'treasury_id'], 'tm_same_shop_treasury_fk')
                ->references(['shop_id', 'id'])
                ->on('treasuries')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('treasury_movements');
    }
};
