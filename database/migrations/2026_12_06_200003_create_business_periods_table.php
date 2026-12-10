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
        Schema::create('business_periods', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('period_number');
            $table->date('business_date');
            $table->string('status', 24)->default('open');
            $table->unsignedTinyInteger('open_slot')
                ->nullable()
                ->storedAs("CASE WHEN status IN ('open', 'closing') THEN 1 ELSE NULL END");
            $table->foreignId('opened_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('opened_at')->useCurrent();
            $table->foreignId('closed_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'id'], 'bp_shop_id_id_unique');
            $table->unique(['shop_id', 'period_number'], 'bp_shop_period_number_unique');
            $table->unique(['shop_id', 'business_date'], 'bp_shop_business_date_unique');
            $table->unique(['shop_id', 'open_slot'], 'bp_shop_single_open_unique');
            $table->index(['shop_id', 'status'], 'bp_shop_status_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('business_periods');
    }
};
