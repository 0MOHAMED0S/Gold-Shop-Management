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
        Schema::table('invoices', function (Blueprint $table) {
            $table->unsignedBigInteger('business_period_id')->nullable()->after('treasury_id');
            $table->index(['shop_id', 'business_period_id'], 'invoices_shop_period_idx');

            $table->foreign(['shop_id', 'business_period_id'], 'invoices_same_shop_period_fk')
                ->references(['shop_id', 'id'])
                ->on('business_periods')
                ->restrictOnDelete();
        });

        Schema::table('consignment_receipts', function (Blueprint $table) {
            $table->foreign(['shop_id', 'merchant_id'], 'cr_same_shop_merchant_fk')
                ->references(['shop_id', 'id'])
                ->on('merchants')
                ->restrictOnDelete();
        });

        Schema::table('gold_items', function (Blueprint $table) {
            $table->foreign(['shop_id', 'merchant_id'], 'gi_same_shop_merchant_fk')
                ->references(['shop_id', 'id'])
                ->on('merchants')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('gold_items', function (Blueprint $table) {
            $table->dropForeign('gi_same_shop_merchant_fk');
        });

        Schema::table('consignment_receipts', function (Blueprint $table) {
            $table->dropForeign('cr_same_shop_merchant_fk');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropForeign('invoices_same_shop_period_fk');
            $table->dropIndex('invoices_shop_period_idx');
            $table->dropColumn('business_period_id');
        });
    }
};
