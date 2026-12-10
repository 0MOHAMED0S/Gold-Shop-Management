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
        Schema::create('workshop_receipts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('workshop_order_id')->unique('wr_order_id_unique');
            $table->string('receipt_number', 64);
            $table->unsignedBigInteger('returned_weight_mg');
            $table->unsignedBigInteger('wastage_mg');
            $table->string('status', 40)->index();
            $table->foreignId('received_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('received_at');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'id'], 'workshop_receipts_shop_id_id_unique');
            $table->unique(['shop_id', 'receipt_number'], 'workshop_receipts_shop_number_unique');

            $table->foreign(['shop_id', 'branch_id'], 'wr_same_shop_branch_fk')
                ->references(['shop_id', 'id'])
                ->on('branches')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'workshop_order_id'], 'wr_same_shop_order_fk')
                ->references(['shop_id', 'id'])
                ->on('workshop_orders')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('workshop_receipts');
    }
};
