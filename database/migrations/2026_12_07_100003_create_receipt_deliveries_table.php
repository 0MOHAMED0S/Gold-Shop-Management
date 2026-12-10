<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('receipt_deliveries', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->uuid('uuid')->unique('receipt_deliveries_uuid_unique');
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('invoice_id');
            $table->string('idempotency_key', 128);
            $table->string('status', 32)->default('pending');
            $table->longText('payload_json');
            $table->unsignedInteger('attempt_count')->default(0);
            $table->unsignedInteger('max_attempts')->default(10);
            $table->string('lease_token', 64)->nullable();
            $table->timestamp('leased_until')->nullable();
            $table->timestamp('next_retry_at')->nullable();
            $table->string('external_receipt_ref', 128)->nullable();
            $table->unsignedSmallInteger('last_http_status')->nullable();
            $table->string('last_error', 1000)->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'id'], 'rcpt_deliv_shop_id_id_unique');
            $table->unique(['shop_id', 'invoice_id'], 'rcpt_deliv_shop_invoice_unique');
            $table->unique(['shop_id', 'idempotency_key'], 'rcpt_deliv_shop_idem_key_unique');

            $table->index(['status', 'next_retry_at', 'leased_until'], 'rcpt_deliv_worker_poll_idx');
            $table->index(['shop_id', 'branch_id', 'status', 'id'], 'rcpt_deliv_shop_br_status_idx');

            $table->foreign(['shop_id', 'invoice_id'], 'rcpt_deliv_same_shop_invoice_fk')
                ->references(['shop_id', 'id'])
                ->on('invoices')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'branch_id'], 'rcpt_deliv_same_shop_branch_fk')
                ->references(['shop_id', 'id'])
                ->on('branches')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receipt_deliveries');
    }
};
