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
        Schema::create('treasuries', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('branch_scope_id')->storedAs('COALESCE(branch_id, 0)');
            $table->string('code', 64);
            $table->string('name', 150);
            $table->char('currency_code', 3)->default('EGP');
            $table->bigInteger('balance_piasters')->default(0);
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['shop_id', 'id'], 'treasuries_shop_id_id_unique');
            $table->unique(['shop_id', 'branch_scope_id'], 'treasuries_shop_branch_scope_unique');
            $table->unique(['shop_id', 'code'], 'treasuries_shop_id_code_unique');

            $table->foreign(['shop_id', 'branch_id'], 'treasuries_same_shop_branch_fk')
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
        Schema::dropIfExists('treasuries');
    }
};
