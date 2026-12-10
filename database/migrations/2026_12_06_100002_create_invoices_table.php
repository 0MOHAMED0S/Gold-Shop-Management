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
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('treasury_id');
            $table->string('invoice_number', 64);
            $table->string('status', 32)->default('completed')->index();
            $table->char('currency_code', 3)->default('EGP');
            $table->unsignedBigInteger('subtotal_piasters');
            $table->unsignedBigInteger('total_piasters');
            $table->unsignedBigInteger('total_weight_mg');
            $table->string('payment_method', 32)->default('cash');
            $table->string('customer_name', 150)->nullable();
            $table->string('customer_phone', 32)->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('sold_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('sold_at');
            $table->timestamps();

            $table->unique(['shop_id', 'id'], 'invoices_shop_id_id_unique');
            $table->unique(['shop_id', 'invoice_number'], 'invoices_shop_invoice_number_unique');
            $table->index(['shop_id', 'branch_id', 'sold_at'], 'invoices_shop_branch_sold_at_idx');
            $table->index(['shop_id', 'sold_at'], 'invoices_shop_sold_at_idx');

            $table->foreign(['shop_id', 'branch_id'], 'invoices_same_shop_branch_fk')
                ->references(['shop_id', 'id'])
                ->on('branches')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'treasury_id'], 'invoices_same_shop_treasury_fk')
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
        Schema::dropIfExists('invoices');
    }
};
