<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_devices', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->uuid('uuid')->unique('pos_devices_uuid_unique');
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('device_code', 64);
            $table->string('name', 150);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('registered_by');
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('revoked_by')->nullable();
            $table->string('revocation_reason', 500)->nullable();
            $table->unsignedBigInteger('last_processed_sequence')->default(0);
            $table->string('processing_lock_owner', 64)->nullable();
            $table->timestamp('processing_lock_until')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['shop_id', 'id'], 'pos_devices_shop_id_id_unique');
            $table->unique(['shop_id', 'device_code'], 'pos_devices_shop_device_code_unique');

            $table->index(['shop_id', 'branch_id', 'is_active'], 'pos_devices_shop_branch_active_idx');
            $table->index(['is_active', 'processing_lock_until'], 'pos_devices_active_lock_idx');

            $table->foreign(['shop_id', 'branch_id'], 'pos_devices_same_shop_branch_fk')
                ->references(['shop_id', 'id'])
                ->on('branches')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'registered_by'], 'pos_devices_same_shop_reg_by_fk')
                ->references(['shop_id', 'id'])
                ->on('users')
                ->restrictOnDelete();

            $table->foreign(['shop_id', 'revoked_by'], 'pos_devices_same_shop_rev_by_fk')
                ->references(['shop_id', 'id'])
                ->on('users')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_devices');
    }
};
