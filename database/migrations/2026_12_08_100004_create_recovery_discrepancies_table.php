<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recovery_discrepancies', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->uuid('uuid')->unique('recovery_discrepancies_uuid_unique');
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('recovery_run_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('category', 24);
            $table->string('discrepancy_type', 64);
            $table->string('status', 32)->default('manual_review_required');
            $table->char('discrepancy_fingerprint', 64);
            $table->string('operation_number', 64)->nullable();
            $table->string('invoice_number', 64)->nullable();
            $table->string('receipt_idempotency_key', 128)->nullable();
            $table->string('external_receipt_ref', 128)->nullable();
            $table->longText('details_json');
            $table->foreignId('reviewed_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_reason', 500)->nullable();
            $table->text('review_notes')->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'id'], 'rd_shop_id_id_unique');
            $table->unique(
                ['shop_id', 'recovery_run_id', 'discrepancy_fingerprint'],
                'rd_shop_run_fingerprint_unique'
            );
            $table->index(['shop_id', 'status', 'category'], 'rd_shop_status_cat_idx');
            $table->index(['shop_id', 'branch_id', 'status'], 'rd_shop_branch_status_idx');
            $table->index(['shop_id', 'operation_number'], 'rd_shop_op_num_idx');

            $table->foreign(['shop_id', 'recovery_run_id'], 'rd_same_shop_run_fk')
                ->references(['shop_id', 'id'])
                ->on('recovery_runs')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'branch_id'], 'rd_same_shop_branch_fk')
                ->references(['shop_id', 'id'])
                ->on('branches')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recovery_discrepancies');
    }
};
