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
        Schema::create('merchant_purchases', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('business_period_id');
            $table->string('purchase_number', 64);
            $table->unsignedTinyInteger('karat')->default(21);
            $table->unsignedBigInteger('gold_weight_mg')->default(0);
            $table->unsignedBigInteger('making_charges_piasters')->default(0);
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

            $table->unique(['shop_id', 'id'], 'mpur_shop_id_id_unique');
            $table->unique(['shop_id', 'purchase_number'], 'mpur_shop_number_unique');
            $table->unique(['shop_id', 'journal_entry_id'], 'mpur_shop_journal_unique');
            $table->unique(['shop_id', 'reversed_by_journal_id'], 'mpur_shop_rev_journal_unique');
            $table->index(['shop_id', 'merchant_id', 'business_period_id'], 'mpur_shop_merchant_period_idx');

            $table->foreign(['shop_id', 'merchant_id'], 'mpur_same_shop_merchant_fk')
                ->references(['shop_id', 'id'])
                ->on('merchants')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'business_period_id'], 'mpur_same_shop_period_fk')
                ->references(['shop_id', 'id'])
                ->on('business_periods')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'journal_entry_id'], 'mpur_same_shop_journal_fk')
                ->references(['shop_id', 'id'])
                ->on('journal_entries')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'reversed_by_journal_id'], 'mpur_same_shop_rev_journal_fk')
                ->references(['shop_id', 'id'])
                ->on('journal_entries')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('merchant_purchases');
    }
};
