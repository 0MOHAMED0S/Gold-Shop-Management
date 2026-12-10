<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recovery_runs', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->uuid('uuid')->unique('recovery_runs_uuid_unique');
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->string('run_key', 128);
            $table->string('backup_snapshot_id', 128)->nullable();
            $table->string('status', 40)->default('started');
            $table->string('verdict', 32)->default('pending');
            $table->unsignedTinyInteger('active_slot')
                ->nullable()
                ->storedAs("CASE WHEN status NOT IN ('completed', 'completed_with_discrepancies', 'failed') THEN 1 ELSE NULL END");
            $table->char('lease_token', 36)->nullable();
            $table->timestamp('leased_until')->nullable();
            $table->longText('checkpoint_json');
            $table->longText('summary_json')->nullable();
            $table->string('failure_code', 64)->nullable();
            $table->text('failure_reason')->nullable();
            $table->foreignId('triggered_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('started_at')->useCurrent();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'id'], 'recovery_runs_shop_id_id_unique');
            $table->unique(['shop_id', 'run_key'], 'recovery_runs_shop_run_key_unique');
            $table->unique(['shop_id', 'active_slot'], 'recovery_runs_shop_single_active_unique');
            $table->index(['shop_id', 'status', 'created_at'], 'recovery_runs_shop_status_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recovery_runs');
    }
};
