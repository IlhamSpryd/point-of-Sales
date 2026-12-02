<?php

declare(strict_types=1);

namespace App\Modules\Organization\Models;

use App\Core\Context\TenantContext;
use App\Core\Traits\AssignsTenant;
use App\Core\Traits\ScopedToTenant;
/** @use HasFactory<Factory<static>> */
use App\Modules\Organization\Services\EmployeeIdGenerator;
use App\Modules\Workforce\Models\Employee;
use App\Support\EmailNormalizer;
use Database\Factories\UserFactory;
use Illuminate\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property int $id
 * @property int|null $tenant_id
 * @property int|null $role_id
 * @property string|null $employee_id
 * @property string $name
 * @property string $email
 * @property string $email_normalized
 * @property string|null $pending_email
 * @property string|null $pending_email_normalized
 * @property Carbon|null $pending_email_requested_at
 * @property Carbon|null $password_changed_at
 * @property string|null $phone_number
 * @property string|null $password_hash
 * @property string|null $pin_hash
 * @property Carbon|null $join_date
 * @property bool $is_active
 * @property Carbon|null $email_verified_at
 * @property int $failed_login_attempts
 * @property Carbon|null $locked_until
 * @property Carbon|null $last_login_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property Carbon|null $two_factor_confirmed_at
 * @property-read bool $is_admin
 * @property-read Tenant|null $tenant
 * @property-read Role|null $role
 * @property int|null $email_uniqueness_key
 * @property array<int|string, mixed>|string|null $two_factor_recovery_codes
 */
class User extends Authenticatable implements \App\Core\Contracts\TenantActorInterface, \Illuminate\Contracts\Auth\MustVerifyEmail
{
    use AssignsTenant;
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use MustVerifyEmail;
    use Notifiable, SoftDeletes;
    use ScopedToTenant;

    protected $fillable = [
        'tenant_id',
        'employee_id',
        'name',
        'email',
        'email_normalized',
        'pending_email',
        'pending_email_normalized',
        'pending_email_requested_at',
        'password_changed_at',
        'phone_number',
        'password',
        'password_hash',
        'pin_hash',
        'cashier_pin',
        'join_date',
        'role_id',
        'is_active',
        'email_verified_at',
        'failed_login_attempts',
        'locked_until',
        'last_login_at',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_confirmed_at',
    ];

    protected $hidden = [
        'password_hash',
        'pin_hash',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'pending_email_requested_at' => 'datetime',
            'password_changed_at' => 'datetime',
            'pin_hash' => 'hashed', // Amankan PIN seperti password
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'join_date' => 'date',
            'last_login_at' => 'datetime',
            'is_active' => 'boolean',
            'failed_login_attempts' => 'integer',
            'locked_until' => 'datetime',
        ];
    }

    public function hasTwoFactorEnabled(): bool
    {
        return ! empty($this->two_factor_secret) && $this->two_factor_confirmed_at !== null;
    }

    public function getId(): int
    {
        return (int) $this->id;
    }

    public function getTenantId(): int
    {
        return (int) $this->tenant_id;
    }

    public function getStoreId(): ?int
    {
        return $this->store_id !== null ? (int) $this->store_id : null;
    }

    public function getName(): string
    {
        return (string) $this->name;
    }

    public function getRoleId(): ?int
    {
        return $this->role_id !== null ? (int) $this->role_id : null;
    }

    public function setStoreIdAttribute(mixed $value): void
    {
        // Table users does not have a store_id column; user-store relations are linked via user_stores pivot.
        // Capturing this mutator prevents SQLSTATE[42S22] Unknown column 'store_id' when Model::unguard() is active.
    }

    public function getStoreIdAttribute(): ?int
    {
        $store = $this->stores()->first();

        return $store ? (int) $store->getKey() : null;
    }

    public function setEmailAttribute(?string $value): void
    {
        $this->attributes['email'] = $value;
        $this->attributes['email_normalized'] = EmailNormalizer::normalize($value);
    }

    public function setPendingEmailAttribute(?string $value): void
    {
        $this->attributes['pending_email'] = $value;
        $this->attributes['pending_email_normalized'] = $value !== null ? EmailNormalizer::normalize($value) : null;
    }

    public function setPasswordAttribute(mixed $value): void
    {
        $hash = $value !== null ? (Hash::needsRehash($value) ? Hash::make($value) : $value) : null;
        $this->attributes['password'] = $hash;
        $this->attributes['password_hash'] = $hash;
    }

    public function setPasswordHashAttribute(mixed $value): void
    {
        $hash = $value !== null ? (Hash::needsRehash($value) ? Hash::make($value) : $value) : null;
        $this->attributes['password_hash'] = $hash;
        $this->attributes['password'] = $hash;
    }

    public function setCashierPinAttribute(?string $value): void
    {
        $hash = $value !== null ? (Hash::needsRehash($value) ? Hash::make($value) : $value) : null;
        $this->attributes['pin_hash'] = $hash;
    }

    public function getCashierPinAttribute(): ?string
    {
        return $this->attributes['pin_hash'] ?? null;
    }

    public function isLockedOut(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }

    public function recordFailedLogin(int $maxAttempts = 5, int $lockoutMinutes = 15): bool
    {
        $attempts = ($this->failed_login_attempts ?? 0) + 1;
        $lockedUntil = null;
        $isNowLocked = false;

        if ($attempts >= $maxAttempts) {
            $lockedUntil = now()->addMinutes($lockoutMinutes);
            $isNowLocked = true;
        }

        $this->forceFill([
            'failed_login_attempts' => $attempts,
            'locked_until' => $lockedUntil,
        ])->save();

        return $isNowLocked;
    }

    public function resetLoginLockout(): void
    {
        if ($this->failed_login_attempts > 0 || $this->locked_until !== null) {
            $this->forceFill([
                'failed_login_attempts' => 0,
                'locked_until' => null,
            ])->save();
        }
    }

    public function getAuthPassword(): string
    {
        return (string) ($this->password_hash ?? $this->password ?? '');
    }

    // Otomatis buat Employee ID saat user baru ditambahkan.
    //
    // DB-001 / XD-03: logika generate TIDAK lagi di sini — dipindahkan ke
    // App\Modules\Organization\Services\EmployeeIdGenerator agar provisioning dan pembuatan user
    // biasa memakai SATU strategi yang sama. `employee_id` di-unique-kan
    // GLOBAL (users_employee_id_unique), jadi nilai wajib unik lintas tenant;
    // maks(id)+1 dan loop exists() tidak dapat menjamin itu pada request
    // konkuren.
    //
    // Presedens: pemanggil yang sudah mengisi employee_id (mis. provisioning)
    // tidak ditimpa. Bila tenant_id belum terisi, AssignsTenant mengisinya
    // lebih dulu pada event `creating` yang sama, sehingga urutan listener
    // tetap benar.
    protected static function booted(): void
    {
        static::creating(function (self $model) {
            if (! empty($model->employee_id)) {
                return;
            }

            if (empty($model->tenant_id)) {
                throw new \RuntimeException(
                    'Tidak dapat membuat employee_id tanpa tenant_id pada user baru.'
                );
            }

            $model->employee_id = EmployeeIdGenerator::next((int) $model->tenant_id);
        });

        static::saving(function (self $model) {
            if (! empty($model->email) && empty($model->email_normalized)) {
                $model->email_normalized = EmailNormalizer::normalize($model->email);
            }
            if (! empty($model->pending_email) && empty($model->pending_email_normalized)) {
                $model->pending_email_normalized = EmailNormalizer::normalize($model->pending_email);
            }
        });
    }

    /**
     * @return BelongsTo<Role, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * @return HasMany<UserStoreRole, $this>
     */
    public function storeRoles(): HasMany
    {
        return $this->hasMany(UserStoreRole::class);
    }

    /**
     * Retrieve all active roles assigned to this user at the specified or active store.
     *
     * @return Collection<int, Role>
     */
    public function rolesForStore(?int $storeId = null): Collection
    {
        $targetStoreId = $storeId ?? (int) (app(TenantContext::class)->getStoreId() ?? $this->store_id ?? 0);
        $roleName = $this->role?->name;

        // Enterprise Owner and global Admin implicitly possess their authority across all stores
        if ($roleName === 'Owner' || (bool) ($this->role->is_admin ?? false)) {
            return collect($this->role ? [$this->role] : []);
        }

        if ($targetStoreId <= 0) {
            return collect($this->role ? [$this->role] : []);
        }

        // @tenant-bypass: auth_lookup
        $activeStoreRoles = UserStoreRole::withoutGlobalScopes()
            ->where('tenant_id', $this->tenant_id)
            ->where('user_id', $this->id)
            ->where('store_id', $targetStoreId)
            ->where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('valid_from')->orWhere('valid_from', '<=', now()->toDateString());
            })
            ->where(function ($q) {
                $q->whereNull('valid_to')->orWhere('valid_to', '>=', now()->toDateString());
            })
            ->with('role')
            ->get()
            ->map(fn ($assignment) => $assignment->role)
            ->filter();

        if ($activeStoreRoles->isNotEmpty()) {
            return $activeStoreRoles->values();
        }

        // Fallback to primary role if belongs to store
        return collect($this->role ? [$this->role] : []);
    }

    /**
     * Checks if the user holds a specific role in the specified store context.
     *
     * @param  string|list<string>  $roleNames
     */
    public function hasRoleInStore(string|array $roleNames, ?int $storeId = null): bool
    {
        $allowed = (array) $roleNames;
        $activeRoles = $this->rolesForStore($storeId);

        return $activeRoles->contains(fn ($r) => in_array($r->name, $allowed, true));
    }

    /**
     * Checks whether user holds permission in the specified store context.
     */
    public function hasPermissionInStore(string $permission, ?int $storeId = null): bool
    {
        $activeRoles = $this->rolesForStore($storeId);

        foreach ($activeRoles as $role) {
            if ($role->hasPermission($permission)) {
                return true;
            }
        }

        return false;
    }

    public function hasPermission(string $permission): bool
    {
        return (bool) $this->role?->hasPermission($permission);
    }

    /**
     * Determines whether the user possesses operational access to the given physical store.
     */
    public function canAccessStore(int|string $storeId): bool
    {
        $storeIdInt = (int) $storeId;
        if ($storeIdInt <= 0) {
            return false;
        }

        $storeBelongsToTenant = app(TenantContext::class)->runAs((int) $this->tenant_id, null, function () use ($storeIdInt): bool {
            return Store::query()
                ->where('tenant_id', (int) $this->tenant_id)
                ->where('id', $storeIdInt)
                ->exists();
        });

        if (! $storeBelongsToTenant) {
            return false;
        }

        $roleName = $this->role?->name;
        if ($roleName === 'Owner' || (bool) ($this->role->is_admin ?? false)) {
            return true;
        }

        if ($this->hasPermission('stores.all') || $this->hasPermission('*')) {
            return true;
        }

        if ($this->stores()->exists()) {
            return $this->stores()->where('stores.id', $storeIdInt)->exists();
        }

        // H-03 fail-closed fallback: if user has no assigned store, allow only if tenant has exactly 1 store
        $allTenantStores = app(TenantContext::class)->runAs((int) $this->tenant_id, null, function () {
            return Store::query()
                ->where('tenant_id', (int) $this->tenant_id)
                ->pluck('id');
        });

        return $allTenantStores->count() === 1 && (int) $allTenantStores->first() === $storeIdInt;
    }

    /**
     * Determines whether the user possesses authority to switch between physical branches.
     * Frontline store personnel (Cashier, Waiter, Barista, Kitchen) cannot switch branches.
     */
    public function canSwitchStores(): bool
    {
        $roleName = $this->role?->name;
        $isOwnerOrAdmin = $roleName === 'Owner' || (bool) ($this->role->is_admin ?? false);

        if ($isOwnerOrAdmin) {
            return true;
        }

        return $this->hasPermission('stores.switch');
    }

    /**
     * Determines whether the user has enterprise authority to view aggregated/consolidated multi-branch data.
     */
    public function canViewConsolidatedStores(): bool
    {
        $roleName = $this->role?->name;
        $isOwnerOrAdmin = $roleName === 'Owner' || (bool) ($this->role->is_admin ?? false);

        if ($isOwnerOrAdmin) {
            return true;
        }

        return $this->hasPermission('stores.all') || $this->hasPermission('dashboard.scope.all_stores');
    }

    public function getDashboardArchetype(): string
    {
        return $this->role?->getDashboardArchetype() ?? 'executive';
    }

    /**
     * Checks whether the user has an open sales shift in the given or current tenant.
     */
    public function hasActiveShift(?int $tenantId = null): bool
    {
        $tenantId = $tenantId ?? (int) $this->tenant_id;
        if (! $tenantId) {
            return false;
        }

        return DB::table('shifts')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $this->id)
            ->where('status', 'open')
            ->exists();
    }

    /**
     * Retrieves the currently open sales shift for this user, if any.
     */
    public function getActiveShift(?int $tenantId = null): mixed
    {
        $tenantId = $tenantId ?? (int) $this->tenant_id;
        if (! $tenantId) {
            return null;
        }

        return DB::table('shifts')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $this->id)
            ->where('status', 'open')
            ->first();
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * @return BelongsToMany<Store, $this>
     */
    public function stores(): BelongsToMany
    {
        return $this->belongsToMany(Store::class, 'user_stores');
    }

    /**
     * @return HasMany<EmailVerificationOtp, $this>
     */
    public function emailVerificationOtps(): HasMany
    {
        return $this->hasMany(EmailVerificationOtp::class);
    }

    /**
     * @return HasMany<UserOAuthIdentity, $this>
     */
    public function oauthIdentities(): HasMany
    {
        return $this->hasMany(UserOAuthIdentity::class);
    }

    /**
     * @return HasMany<UserInvitation, $this>
     */
    public function sentInvitations(): HasMany
    {
        return $this->hasMany(UserInvitation::class, 'invited_by_user_id');
    }

    public function getIsAdminAttribute(): bool
    {
        return $this->role ? (bool) $this->role->is_admin : false;
    }

    /**
     * @return HasMany<\App\Modules\Sales\Models\Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(\App\Modules\Sales\Models\Order::class, 'user_id');
    }

    /**
     * @return HasOne<Employee, $this>
     */
    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class, 'user_id');
    }

    /**
     * Route binding di-scope ke tenant pada konteks aktif (404 bila lintas tenant).
     * Login tidak melewati route binding, sehingga tidak terpengaruh (BD-7 aman).
     * Fail-closed: jika tenant context tidak ada dan tidak dalam explicit bypass, tolak resolusi.
     */
    public function resolveRouteBinding($value, $field = null)
    {
        $context = app(TenantContext::class);

        if ($context->isBypassed()) {
            return static::query()->where($field ?? $this->getRouteKeyName(), $value)->first();
        }

        if ($context->hasTenant()) {
            return static::query()
                ->where('tenant_id', $context->requireTenantId())
                ->where($field ?? $this->getRouteKeyName(), $value)
                ->first();
        }

        return null;
    }
}
