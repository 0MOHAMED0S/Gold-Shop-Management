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
        Schema::create('consignment_receipts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('receipt_number', 64);
            $table->unsignedBigInteger('merchant_id')->nullable()->index();
            $table->string('merchant_code', 64);
            $table->string('merchant_name', 150);
            $table->unsignedBigInteger('total_weight_mg');
            $table->text('notes')->nullable();
            $table->foreignId('received_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('received_at');
            $table->timestamps();

            $table->unique(['shop_id', 'id'], 'consignment_receipts_shop_id_id_unique');
            $table->unique(['shop_id', 'receipt_number'], 'consignment_receipts_shop_number_unique');

            $table->foreign(['shop_id', 'branch_id'], 'cr_same_shop_branch_fk')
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
        Schema::dropIfExists('consignment_receipts');
    }
};
