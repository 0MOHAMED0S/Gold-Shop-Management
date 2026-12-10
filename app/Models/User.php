<?php

namespace App\Models;

use App\Models\Concerns\GeneratesUuid;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use GeneratesUuid;
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasRoles;
    use Notifiable;
    use SoftDeletes;

    protected string $guard_name = 'sanctum';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'uuid',
        'shop_id',
        'employee_code',
        'name',
        'email',
        'phone',
        'password',
        'is_platform_admin',
        'is_active',
        'all_branches_access',
        'otp_enabled',
        'otp_channel',
        'otp_verified_at',
        'email_verified_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'is_platform_admin' => 'boolean',
            'is_active' => 'boolean',
            'all_branches_access' => 'boolean',
            'otp_enabled' => 'boolean',
            'otp_verified_at' => 'datetime',
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'branch_user')
            ->using(BranchUser::class)
            ->withPivot(['shop_id', 'is_default', 'is_active', 'assigned_by'])
            ->withTimestamps();
    }

    public function activeBranches(): BelongsToMany
    {
        return $this->branches()
            ->wherePivot('is_active', true)
            ->where('branches.is_active', true);
    }

    public function scopeForShop(Builder $query, int|Shop $shop): Builder
    {
        $shopId = $shop instanceof Shop ? $shop->getKey() : $shop;

        return $query->where($this->qualifyColumn('shop_id'), $shopId);
    }

    public function isPlatformAdmin(): bool
    {
        return (bool) $this->is_platform_admin && $this->shop_id === null;
    }

    public function isTenantUser(): bool
    {
        return ! $this->is_platform_admin && $this->shop_id !== null;
    }

    public function hasAllBranchesAccess(): bool
    {
        return $this->isTenantUser() && (bool) $this->all_branches_access;
    }

    public function hasBranchAccess(int $branchId): bool
    {
        if (! $this->isTenantUser()) {
            return false;
        }

        if ($this->hasAllBranchesAccess()) {
            return Branch::query()
                ->where('id', $branchId)
                ->where('shop_id', $this->shop_id)
                ->where('is_active', true)
                ->exists();
        }

        return $this->activeBranches()
            ->where('branches.id', $branchId)
            ->wherePivot('shop_id', $this->shop_id)
            ->exists();
    }
}
