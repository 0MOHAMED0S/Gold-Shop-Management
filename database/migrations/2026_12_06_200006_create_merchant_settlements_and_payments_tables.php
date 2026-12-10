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
        Schema::create('merchant_settlements', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('business_period_id');
            $table->string('settlement_number', 64);
            $table->unsignedTinyInteger('karat')->default(21);
            $table->unsignedBigInteger('weight_mg');
            $table->unsignedBigInteger('rate_piasters_per_gram');
            $table->unsignedBigInteger('total_piasters');
            $table->string('rounding_mode', 16)->default('HALF_UP');
            $table->string('status', 24)->default('active');
            $table->unsignedBigInteger('journal_entry_id')->nullable();
            $table->unsignedBigInteger('reversed_by_journal_id')->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->foreignId('reversed_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->string('reversal_reason', 500)->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();

            $table->unique(['shop_id', 'id'], 'ms_shop_id_id_unique');
            $table->unique(['shop_id', 'settlement_number'], 'ms_shop_number_unique');
            $table->unique(['shop_id', 'journal_entry_id'], 'ms_shop_journal_unique');
            $table->unique(['shop_id', 'reversed_by_journal_id'], 'ms_shop_rev_journal_unique');
            $table->index(['shop_id', 'merchant_id', 'status'], 'ms_shop_merchant_status_idx');

            $table->foreign(['shop_id', 'merchant_id'], 'ms_same_shop_merchant_fk')
                ->references(['shop_id', 'id'])
                ->on('merchants')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'business_period_id'], 'ms_same_shop_period_fk')
                ->references(['shop_id', 'id'])
                ->on('business_periods')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'journal_entry_id'], 'ms_same_shop_journal_fk')
                ->references(['shop_id', 'id'])
                ->on('journal_entries')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'reversed_by_journal_id'], 'ms_same_shop_rev_journal_fk')
                ->references(['shop_id', 'id'])
                ->on('journal_entries')
                ->restrictOnDelete();
        });

        Schema::create('merchant_settlement_items', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('merchant_settlement_id');
            $table->unsignedBigInteger('gold_item_id');
            $table->unsignedBigInteger('active_gold_item_id')->nullable();
            $table->unsignedBigInteger('weight_mg');
            $table->unsignedTinyInteger('karat');
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['shop_id', 'merchant_settlement_id', 'gold_item_id'], 'msi_shop_settlement_item_unique');
            $table->unique(['shop_id', 'active_gold_item_id'], 'msi_shop_active_item_unique');

            $table->foreign(['shop_id', 'merchant_settlement_id'], 'msi_same_shop_settlement_fk')
                ->references(['shop_id', 'id'])
                ->on('merchant_settlements')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'gold_item_id'], 'msi_same_shop_item_fk')
                ->references(['shop_id', 'id'])
                ->on('gold_items')
                ->restrictOnDelete();
        });

        Schema::create('merchant_payments', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('business_period_id');
            $table->unsignedBigInteger('settlement_id')->nullable();
            $table->unsignedBigInteger('treasury_id')->nullable();
            $table->unsignedBigInteger('treasury_movement_id')->nullable();
            $table->unsignedBigInteger('reversal_treasury_movement_id')->nullable();
            $table->string('payment_number', 64);
            $table->unsignedBigInteger('amount_piasters');
            $table->string('payment_method', 32)->default('cash');
            $table->string('status', 24)->default('active');
            $table->unsignedBigInteger('journal_entry_id')->nullable();
            $table->unsignedBigInteger('reversed_by_journal_id')->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->foreignId('reversed_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->string('reversal_reason', 500)->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();

            $table->unique(['shop_id', 'id'], 'mp_shop_id_id_unique');
            $table->unique(['shop_id', 'payment_number'], 'mp_shop_number_unique');
            $table->unique(['shop_id', 'journal_entry_id'], 'mp_shop_journal_unique');
            $table->unique(['shop_id', 'reversed_by_journal_id'], 'mp_shop_rev_journal_unique');
            $table->index(['shop_id', 'settlement_id', 'status'], 'mp_shop_settlement_status_idx');
            $table->index(['shop_id', 'merchant_id', 'business_period_id'], 'mp_shop_merchant_period_idx');

            $table->foreign(['shop_id', 'branch_id'], 'mp_same_shop_branch_fk')
                ->references(['shop_id', 'id'])
                ->on('branches')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'merchant_id'], 'mp_same_shop_merchant_fk')
                ->references(['shop_id', 'id'])
                ->on('merchants')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'business_period_id'], 'mp_same_shop_period_fk')
                ->references(['shop_id', 'id'])
                ->on('business_periods')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'settlement_id'], 'mp_same_shop_settlement_fk')
                ->references(['shop_id', 'id'])
                ->on('merchant_settlements')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'treasury_id'], 'mp_same_shop_treasury_fk')
                ->references(['shop_id', 'id'])
                ->on('treasuries')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'journal_entry_id'], 'mp_same_shop_journal_fk')
                ->references(['shop_id', 'id'])
                ->on('journal_entries')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'reversed_by_journal_id'], 'mp_same_shop_rev_journal_fk')
                ->references(['shop_id', 'id'])
                ->on('journal_entries')
                ->restrictOnDelete();

            $table->foreign('treasury_movement_id', 'mp_treasury_movement_fk')
                ->references('id')
                ->on('treasury_movements')
                ->restrictOnDelete();

            $table->foreign('reversal_treasury_movement_id', 'mp_rev_treasury_movement_fk')
                ->references('id')
                ->on('treasury_movements')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('merchant_payments');
        Schema::dropIfExists('merchant_settlement_items');
        Schema::dropIfExists('merchant_settlements');
    }
};
