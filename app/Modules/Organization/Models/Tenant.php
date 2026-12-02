<?php

namespace App\Modules\Organization\Models;

use App\Core\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property int|null $owner_user_id
 */
class Tenant extends Model
{
    use SoftDeletes;

    public const ONBOARDING_PENDING = 'pending';

    public const ONBOARDING_PENDING_VERIFICATION = 'pending_verification';

    public const ONBOARDING_BUSINESS_PROFILE = 'onboarding_business_profile';

    public const ONBOARDING_INITIAL_BRANCH = 'onboarding_initial_branch';

    public const ONBOARDING_COMPLETED = 'completed';

    public const ACCESS_PENDING = 'pending';

    public const ACCESS_PROVISIONING = 'provisioning';

    public const ACCESS_ACTIVE = 'active';

    public const ACCESS_SUSPENDED = 'suspended';

    public const ACCESS_SUSPENDED_ADMIN = 'suspended_admin';

    public const ACCESS_SUSPENDED_BILLING = 'suspended_billing';

    public const ACCESS_OFFBOARDED = 'offboarded';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUS_PURGED = 'purged';

    public const ACCESS_ARCHIVED = 'archived';

    public const ACCESS_PURGED = 'purged';

    public const SUBSCRIPTION_TRIAL = 'trialing';

    public const SUBSCRIPTION_TRIALING = 'trialing';

    public const SUBSCRIPTION_ACTIVE = 'active';

    public const SUBSCRIPTION_PAST_DUE = 'past_due';

    public const SUBSCRIPTION_CANCELED = 'canceled';

    public const SUBSCRIPTION_UNPAID = 'unpaid';

    protected $fillable = [
        'name',
        'slug',
        'status',
        'onboarding_status',
        'onboarding_completed_at',
        'access_status',
        'subscription_status',
        'subscription_plan',
        'country_code',
        'primary_industry',
        'business_subtype',
        'subdomain',
        'provisioning_idempotency_key',
        'readiness_status',
        'readiness_checked_at',
    ];

    public function setSubdomainAttribute(mixed $value): void
    {
        $this->attributes['slug'] = $value;
    }

    public function getSubdomainAttribute(): ?string
    {
        return $this->attributes['slug'] ?? null;
    }

    protected $casts = [
        'onboarding_completed_at' => 'datetime',
        'readiness_checked_at' => 'datetime',
    ];

    public function isOnboardingCompleted(): bool
    {
        return $this->onboarding_status === self::ONBOARDING_COMPLETED;
    }

    public function effectiveVertical(): string
    {
        $vertical = (string) ($this->primary_industry ?? 'hybrid');

        return in_array($vertical, ['fnb', 'retail', 'hybrid'], true) ? $vertical : 'hybrid';
    }

    public function supportsFnb(): bool
    {
        return in_array($this->effectiveVertical(), ['fnb', 'hybrid'], true);
    }

    public function supportsRetail(): bool
    {
        return in_array($this->effectiveVertical(), ['retail', 'hybrid'], true);
    }

    public function isOperational(): bool
    {
        return $this->isOnboardingCompleted() && $this->access_status === self::ACCESS_ACTIVE;
    }

    public function isSuspended(): bool
    {
        return in_array($this->access_status, [self::ACCESS_SUSPENDED, self::ACCESS_SUSPENDED_ADMIN, self::ACCESS_SUSPENDED_BILLING], true)
            || $this->status === 'suspended';
    }

    public function isArchived(): bool
    {
        return strtolower((string) ($this->status ?? '')) === self::STATUS_ARCHIVED
            || strtolower((string) ($this->access_status ?? '')) === self::ACCESS_ARCHIVED;
    }

    public function isPurged(): bool
    {
        return strtolower((string) ($this->status ?? '')) === self::STATUS_PURGED
            || strtolower((string) ($this->access_status ?? '')) === self::ACCESS_PURGED;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        // @tenant-bypass: auth_lookup
        return $this->belongsTo(User::class, 'owner_user_id')->withoutGlobalScopes();
    }

    /**
     * @return HasMany<Store, $this>
     */
    public function stores(): HasMany
    {
        // @tenant-bypass: superadmin
        return $this->hasMany(Store::class)->withoutGlobalScope(TenantScope::class);
    }

    /**
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        // @tenant-bypass: superadmin
        return $this->hasMany(User::class)->withoutGlobalScope(TenantScope::class);
    }
}
