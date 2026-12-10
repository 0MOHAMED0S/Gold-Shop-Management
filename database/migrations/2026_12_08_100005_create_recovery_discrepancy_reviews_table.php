<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recovery_discrepancy_reviews', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->foreignId('shop_id')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedBigInteger('recovery_discrepancy_id');
            $table->string('previous_status', 32);
            $table->string('new_status', 32);
            $table->string('reason', 500);
            $table->text('notes')->nullable();
            $table->foreignId('actor_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['shop_id', 'recovery_discrepancy_id', 'created_at'], 'rdr_shop_disc_created_idx');

            $table->foreign(['shop_id', 'recovery_discrepancy_id'], 'rdr_same_shop_disc_fk')
                ->references(['shop_id', 'id'])
                ->on('recovery_discrepancies')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recovery_discrepancy_reviews');
    }
};
