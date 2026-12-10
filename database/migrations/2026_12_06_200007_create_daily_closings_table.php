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
        Schema::create('daily_closings', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('business_period_id');
            $table->unsignedBigInteger('period_number');
            $table->date('business_date');
            $table->unsignedInteger('journal_entries_count')->default(0);
            $table->unsignedInteger('invoices_count')->default(0);
            $table->unsignedBigInteger('invoices_total_piasters')->default(0);
            $table->bigInteger('total_merchant_payable_gold_mg')->default(0);
            $table->bigInteger('total_merchant_payable_money_piasters')->default(0);
            $table->longText('merchant_statements');
            $table->longText('summary_payload');
            $table->char('snapshot_checksum', 64);
            $table->foreignId('closed_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('closed_at')->useCurrent();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['shop_id', 'id'], 'dc_shop_id_id_unique');
            $table->unique(['shop_id', 'business_period_id'], 'dc_shop_period_unique');
            $table->index(['shop_id', 'business_date'], 'dc_shop_date_idx');

            $table->foreign(['shop_id', 'business_period_id'], 'dc_same_shop_period_fk')
                ->references(['shop_id', 'id'])
                ->on('business_periods')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('daily_closings');
    }
};
