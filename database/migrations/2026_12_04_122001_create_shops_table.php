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
        Schema::create('shops', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('code', 64)->unique();
            $table->string('name', 150);
            $table->string('slug', 120)->unique();
            $table->boolean('has_branches')->default(false);
            $table->string('status', 32)->default('active')->index();
            $table->char('currency_code', 3)->default('EGP');
            $table->string('timezone', 64)->default('Africa/Cairo');
            $table->unsignedBigInteger('owner_user_id')->nullable()->index();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('shops');
    }
};
