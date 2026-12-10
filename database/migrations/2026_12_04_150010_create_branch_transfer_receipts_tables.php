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
        Schema::create('branch_transfer_receipts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('branch_transfer_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('receipt_number', 64);
            $table->text('notes')->nullable();
            $table->foreignId('received_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('received_at');
            $table->timestamps();

            $table->unique(['shop_id', 'id'], 'btr_shop_id_id_unique');
            $table->unique(['shop_id', 'receipt_number'], 'btr_shop_number_unique');

            $table->foreign(['shop_id', 'branch_transfer_id'], 'btr_same_shop_transfer_fk')
                ->references(['shop_id', 'id'])
                ->on('branch_transfers')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'branch_id'], 'btr_same_shop_branch_fk')
                ->references(['shop_id', 'id'])
                ->on('branches')
                ->restrictOnDelete();
        });

        Schema::create('branch_transfer_receipt_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('branch_transfer_receipt_id');
            $table->unsignedBigInteger('branch_transfer_id');
            $table->unsignedBigInteger('branch_transfer_item_id');
            $table->unsignedBigInteger('gold_item_id');
            $table->unsignedBigInteger('weight_mg');
            $table->timestamp('created_at')->useCurrent();

            // Prevents duplicate receipt of the same item within a transfer at DB level.
            $table->unique(['shop_id', 'branch_transfer_id', 'gold_item_id'], 'btri_shop_transfer_item_unique');

            $table->foreign(['shop_id', 'branch_transfer_receipt_id'], 'btri_same_shop_receipt_fk')
                ->references(['shop_id', 'id'])
                ->on('branch_transfer_receipts')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'branch_transfer_id'], 'btri_same_shop_transfer_fk')
                ->references(['shop_id', 'id'])
                ->on('branch_transfers')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'branch_transfer_item_id'], 'btri_same_shop_bti_fk')
                ->references(['shop_id', 'id'])
                ->on('branch_transfer_items')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'gold_item_id'], 'btri_same_shop_gold_item_fk')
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
        Schema::dropIfExists('branch_transfer_receipt_items');
        Schema::dropIfExists('branch_transfer_receipts');
    }
};
