<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_operations', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->uuid('uuid')->unique('sync_operations_uuid_unique');
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('device_id');
            $table->unsignedBigInteger('sequence_number');
            $table->string('operation_type', 32);
            $table->string('client_operation_id', 128)->nullable();
            $table->char('payload_hash', 64);
            $table->longText('payload_json');
            $table->string('status', 32)->default('waiting');
            $table->string('resolution_type', 32)->nullable();
            $table->string('processing_lease_token', 64)->nullable();
            $table->timestamp('processing_started_at')->nullable();
            $table->unsignedInteger('attempt_count')->default(0);
            $table->timestamp('next_retry_at')->nullable();
            $table->unsignedBigInteger('submitted_by_user_id');
            $table->unsignedBigInteger('result_invoice_id')->nullable();
            $table->longText('result_payload')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->timestamp('client_created_at')->useCurrent();
            $table->date('intended_business_date');
            $table->unsignedBigInteger('blocked_business_period_id')->nullable();
            $table->unsignedBigInteger('posted_business_period_id')->nullable();
            $table->unsignedBigInteger('blocked_treasury_id')->nullable();
            $table->unsignedBigInteger('selected_treasury_id')->nullable();
            $table->string('resolution_action', 32)->nullable();
            $table->unsignedBigInteger('resolved_by_user_id')->nullable();
            $table->string('resolution_reason', 500)->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('received_at')->useCurrent();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'id'], 'sync_ops_shop_id_id_unique');
            $table->unique(['shop_id', 'device_id', 'sequence_number'], 'sync_ops_shop_device_seq_unique');

            $table->index(['shop_id', 'device_id', 'status', 'sequence_number'], 'sync_ops_device_status_seq_idx');
            $table->index(['status', 'next_retry_at', 'device_id'], 'sync_ops_worker_poll_idx');
            $table->index(['shop_id', 'branch_id', 'received_at'], 'sync_ops_shop_branch_recv_idx');
            $table->index(['shop_id', 'status', 'resolution_type', 'intended_business_date'], 'sync_ops_shop_status_res_date_idx');

            $table->foreign(['shop_id', 'device_id'], 'sync_ops_same_shop_device_fk')
                ->references(['shop_id', 'id'])
                ->on('pos_devices')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'branch_id'], 'sync_ops_same_shop_branch_fk')
                ->references(['shop_id', 'id'])
                ->on('branches')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'submitted_by_user_id'], 'sync_ops_same_shop_submitter_fk')
                ->references(['shop_id', 'id'])
                ->on('users')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'result_invoice_id'], 'sync_ops_same_shop_invoice_fk')
                ->references(['shop_id', 'id'])
                ->on('invoices')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'blocked_business_period_id'], 'sync_ops_same_shop_blk_period_fk')
                ->references(['shop_id', 'id'])
                ->on('business_periods')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'posted_business_period_id'], 'sync_ops_same_shop_pst_period_fk')
                ->references(['shop_id', 'id'])
                ->on('business_periods')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'blocked_treasury_id'], 'sync_ops_same_shop_blk_trs_fk')
                ->references(['shop_id', 'id'])
                ->on('treasuries')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'selected_treasury_id'], 'sync_ops_same_shop_sel_trs_fk')
                ->references(['shop_id', 'id'])
                ->on('treasuries')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'resolved_by_user_id'], 'sync_ops_same_shop_resolver_fk')
                ->references(['shop_id', 'id'])
                ->on('users')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_operations');
    }
};
