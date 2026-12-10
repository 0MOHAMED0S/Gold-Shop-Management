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
        Schema::create('ledger_accounts', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->unsignedBigInteger('merchant_scope_id')
                ->storedAs('COALESCE(merchant_id, 0)');
            $table->string('code', 64);
            $table->string('name', 150);
            $table->string('account_type', 32);
            $table->string('account_role', 48);
            $table->string('system_role_key', 48)
                ->nullable()
                ->storedAs("CASE WHEN account_role <> 'custom' THEN account_role ELSE NULL END");
            $table->string('unit', 16);
            $table->string('normal_balance', 16);
            $table->unsignedTinyInteger('karat')->nullable();
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['shop_id', 'id'], 'ledger_accounts_shop_id_id_unique');
            $table->unique(['shop_id', 'code'], 'ledger_accounts_shop_code_unique');
            $table->unique(['shop_id', 'merchant_scope_id', 'system_role_key'], 'ledger_accounts_shop_merchant_role_unique');
            $table->index(['shop_id', 'merchant_id', 'account_role'], 'ledger_accounts_shop_merchant_idx');

            $table->foreign(['shop_id', 'merchant_id'], 'la_same_shop_merchant_fk')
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
        Schema::dropIfExists('ledger_accounts');
    }
};
