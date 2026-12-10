<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recovery_run_steps', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('recovery_run_id');
            $table->string('step_name', 64);
            $table->string('item_key', 128)->default('__step__');
            $table->string('status', 24)->default('pending');
            $table->unsignedInteger('attempt_count')->default(0);
            $table->longText('result_json')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['shop_id', 'recovery_run_id', 'step_name', 'item_key'],
                'rrs_shop_run_step_item_unique'
            );
            $table->index(['shop_id', 'recovery_run_id', 'status'], 'rrs_shop_run_status_idx');

            $table->foreign(['shop_id', 'recovery_run_id'], 'rrs_same_shop_run_fk')
                ->references(['shop_id', 'id'])
                ->on('recovery_runs')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recovery_run_steps');
    }
};
