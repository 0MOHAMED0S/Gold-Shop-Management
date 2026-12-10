<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Remove implicit MariaDB ON UPDATE CURRENT_TIMESTAMP behavior on invoices.sold_at
     * by declaring an explicit DEFAULT CURRENT_TIMESTAMP without ON UPDATE (AUD-P2-05).
     */
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->timestamp('sold_at')->useCurrent()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->timestamp('sold_at')->change();
        });
    }
};
