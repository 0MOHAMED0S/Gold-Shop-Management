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
        Schema::create('journal_entries', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('business_period_id');
            $table->string('entry_number', 64);
            $table->string('entry_type', 48);
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('source_type', 120)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unsignedBigInteger('reversed_entry_id')->nullable();
            $table->string('description', 500);
            $table->unsignedBigInteger('total_debit_piasters')->default(0);
            $table->unsignedBigInteger('total_credit_piasters')->default(0);
            $table->unsignedBigInteger('total_debit_mg')->default(0);
            $table->unsignedBigInteger('total_credit_mg')->default(0);
            $table->foreignId('posted_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('posted_at')->useCurrent();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['shop_id', 'id'], 'je_shop_id_id_unique');
            $table->unique(['shop_id', 'entry_number'], 'je_shop_entry_number_unique');
            $table->unique(['shop_id', 'reversed_entry_id'], 'je_shop_reversed_entry_unique');
            $table->unique(['shop_id', 'entry_type', 'source_type', 'source_id'], 'je_shop_source_type_unique');
            $table->index(['shop_id', 'business_period_id', 'id'], 'je_shop_period_id_idx');
            $table->index(['shop_id', 'merchant_id', 'business_period_id'], 'je_shop_merchant_period_idx');
            $table->index(['shop_id', 'source_type', 'source_id'], 'je_shop_source_idx');

            $table->foreign(['shop_id', 'business_period_id'], 'je_same_shop_period_fk')
                ->references(['shop_id', 'id'])
                ->on('business_periods')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'branch_id'], 'je_same_shop_branch_fk')
                ->references(['shop_id', 'id'])
                ->on('branches')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'merchant_id'], 'je_same_shop_merchant_fk')
                ->references(['shop_id', 'id'])
                ->on('merchants')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'reversed_entry_id'], 'je_same_shop_reversed_fk')
                ->references(['shop_id', 'id'])
                ->on('journal_entries')
                ->restrictOnDelete();
        });

        Schema::create('journal_lines', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('journal_entry_id');
            $table->unsignedSmallInteger('line_number');
            $table->unsignedBigInteger('ledger_account_id');
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->unsignedTinyInteger('karat')->nullable();
            $table->unsignedBigInteger('debit_piasters')->default(0);
            $table->unsignedBigInteger('credit_piasters')->default(0);
            $table->unsignedBigInteger('debit_mg')->default(0);
            $table->unsignedBigInteger('credit_mg')->default(0);
            $table->string('memo', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['shop_id', 'journal_entry_id', 'line_number'], 'jl_shop_entry_line_unique');
            $table->index(['shop_id', 'merchant_id', 'ledger_account_id'], 'jl_shop_merchant_account_idx');
            $table->index(['shop_id', 'ledger_account_id', 'journal_entry_id'], 'jl_shop_account_entry_idx');

            $table->foreign(['shop_id', 'journal_entry_id'], 'jl_same_shop_entry_fk')
                ->references(['shop_id', 'id'])
                ->on('journal_entries')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'ledger_account_id'], 'jl_same_shop_account_fk')
                ->references(['shop_id', 'id'])
                ->on('ledger_accounts')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'merchant_id'], 'jl_same_shop_merchant_fk')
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
        Schema::dropIfExists('journal_lines');
        Schema::dropIfExists('journal_entries');
    }
};
