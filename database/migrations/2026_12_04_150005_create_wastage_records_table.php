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
        Schema::create('wastage_records', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('workshop_order_id');
            $table->unsignedBigInteger('workshop_receipt_id')->unique('wastage_receipt_id_unique');
            $table->unsignedTinyInteger('karat');
            $table->unsignedBigInteger('wastage_mg');
            $table->unsignedBigInteger('allowed_wastage_mg');
            $table->string('status', 40)->index();
            $table->foreignId('approved_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('approval_notes')->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'id'], 'wastage_records_shop_id_id_unique');

            $table->foreign(['shop_id', 'branch_id'], 'wastage_same_shop_branch_fk')
                ->references(['shop_id', 'id'])
                ->on('branches')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'workshop_order_id'], 'wastage_same_shop_order_fk')
                ->references(['shop_id', 'id'])
                ->on('workshop_orders')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'workshop_receipt_id'], 'wastage_same_shop_receipt_fk')
                ->references(['shop_id', 'id'])
                ->on('workshop_receipts')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('wastage_records');
    }
};
