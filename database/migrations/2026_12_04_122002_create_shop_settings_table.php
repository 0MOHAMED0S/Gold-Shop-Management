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
        Schema::create('shop_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')
                ->unique()
                ->constrained('shops')
                ->restrictOnDelete();
            $table->unsignedTinyInteger('default_karat')->default(21);
            $table->unsignedBigInteger('allowed_wastage_mg')->default(200);
            $table->string('wastage_limit_mode', 32)->default('fixed_mg');
            $table->boolean('require_owner_approval_above_wastage')->default(true);
            $table->boolean('allow_sale_on_closed_day')->default(false);
            $table->boolean('auto_open_next_period_on_close')->default(false);
            $table->boolean('receipt_delivery_enabled')->default(true);
            $table->json('extra_settings')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('shop_settings');
    }
};
