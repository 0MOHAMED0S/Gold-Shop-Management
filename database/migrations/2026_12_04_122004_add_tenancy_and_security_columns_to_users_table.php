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
        Schema::table('users', function (Blueprint $table) {
            $table->uuid('uuid')->unique()->after('id');
            $table->foreignId('shop_id')
                ->nullable()
                ->after('uuid')
                ->constrained('shops')
                ->restrictOnDelete();
            $table->string('employee_code', 64)->nullable()->after('shop_id');
            $table->string('phone', 32)->nullable()->after('email');
            $table->boolean('is_platform_admin')->default(false)->after('password')->index();
            $table->boolean('is_active')->default(true)->after('is_platform_admin')->index();
            $table->boolean('all_branches_access')->default(false)->after('is_active');
            $table->boolean('otp_enabled')->default(false)->after('all_branches_access');
            $table->string('otp_channel', 32)->nullable()->after('otp_enabled');
            $table->timestamp('otp_verified_at')->nullable()->after('otp_channel');
            $table->softDeletes();

            $table->unique(['shop_id', 'employee_code'], 'users_shop_id_employee_code_unique');
            $table->unique(['shop_id', 'id'], 'users_shop_id_id_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['shop_id']);
            $table->dropUnique('users_shop_id_id_unique');
            $table->dropUnique('users_shop_id_employee_code_unique');
            $table->dropSoftDeletes();
            $table->dropColumn([
                'uuid',
                'shop_id',
                'employee_code',
                'phone',
                'is_platform_admin',
                'is_active',
                'all_branches_access',
                'otp_enabled',
                'otp_channel',
                'otp_verified_at',
            ]);
        });
    }
};
