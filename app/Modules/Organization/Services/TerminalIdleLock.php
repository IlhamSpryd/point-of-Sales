<?php

declare(strict_types=1);

namespace App\Modules\Organization\Services;

use App\Core\Context\TenantContext;
use App\Modules\Organization\Models\User;
use App\Platform\Configuration\TypedConfigService;

final class TerminalIdleLock
{
    public function __construct(
        private readonly CashierPinService $pins,
        private readonly TypedConfigService $config,
        private readonly TenantContext $context,
    ) {}

    public function minutes(User $user): int
    {
        if (! $user->is_active || ! $this->pins->hasPin($user) || $this->context->getStoreId() === null) {
            return 0;
        }

        return max(0, (int) $this->config->get('pos.auto_lock_minutes', $this->context->getStoreId()));
    }

    public function isLocked(User $user): bool
    {
        return $this->minutes($user) > 0 && session()->get($this->key($user), false) === true;
    }

    public function lock(User $user): void
    {
        if ($this->minutes($user) > 0) {
            session()->put($this->key($user), true);
        }
    }

    public function unlock(User $user, string $pin): bool
    {
        if (! $this->isLocked($user)) {
            return true;
        }
        if (preg_match('/^\d{4,6}$/D', $pin) !== 1 || ! $this->pins->verifyPin($user, $pin)) {
            return false;
        }

        session()->forget($this->key($user));

        return true;
    }

    private function key(User $user): string
    {
        return sprintf('pos.idle_lock.%d.%d.%d', $user->tenant_id, $this->context->requireStoreId(), $user->id);
    }
}
