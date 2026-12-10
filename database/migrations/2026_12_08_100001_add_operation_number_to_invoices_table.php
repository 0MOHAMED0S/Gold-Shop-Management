<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('operation_number', 64)
                ->nullable()
                ->after('invoice_number');

            $table->unique(['shop_id', 'operation_number'], 'invoices_shop_operation_number_unique');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropUnique('invoices_shop_operation_number_unique');
            $table->dropColumn('operation_number');
        });
    }
};
