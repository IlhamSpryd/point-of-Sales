<?php

declare(strict_types=1);

namespace App\Policies;

use App\Core\Context\TenantContext;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\User;
use App\Modules\Sales\Models\Order;

/**
 * [D2-BE-004] Policy Order: kecocokan tenant_id & store_id WAJIB, ditambah
 * peran yang berwenang. Owner/Manager penuh; Kasir hanya buat & lihat.
 */
class OrderPolicy
{
    private function sameTenant(User $user, Order $order): bool
    {
        return (int) $user->tenant_id === (int) $order->tenant_id;
    }

    private function sameStore(User $user, Order $order): bool
    {
        $role = $user->role;
        if ($role && ($role->name === 'Owner' || (bool) $role->is_admin)) {
            return true;
        }

        if (isset($user->store_id)) {
            return (int) $user->store_id === (int) $order->store_id;
        }

        return $user->stores()->where('stores.id', $order->store_id)->exists();
    }

    public function create(User $user): bool
    {
        return in_array($user->role?->name, ['Owner', 'Manager', 'Kasir', 'Cashier', 'Admin', 'Waiter'], true)
            || (bool) $user->role?->is_admin
            || (bool) $user->role?->hasPermission('can_create_order')
            || (bool) $user->role?->hasPermission('orders.create');
    }

    /**
     * Order-only terminal mode (OQ-09).
     *
     * Waiters take dine-in orders and dispatch them to the kitchen, but must
     * never capture payment, open the cash drawer, or void an order. Every
     * cashier-capable role returns true here; the Waiter role returns false and
     * is therefore rejected server-side by `TransactionController::store()`.
     */
    public function capturePayment(User $user): bool
    {
        $roleName = $user->role?->name;

        return in_array($roleName, ['Owner', 'Manager', 'Kasir', 'Cashier', 'Admin', 'Supervisor'], true)
            || (bool) $user->role?->is_admin
            || (bool) $user->role?->hasPermission('payments.create')
            || (bool) $user->role?->hasPermission('pos.payment');
    }

    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Order $order): bool
    {
        return $this->sameTenant($user, $order) && $this->sameStore($user, $order);
    }

    public function confirmHandover(User $user, Order $order): bool
    {
        return $this->view($user, $order)
            && $user->is_active
            && $this->create($user)
            && $order->recognition_requires_handover
            && ($order->isPaid() || ($order->order_status === \App\Enums\OrderStatus::Pending && $order->isOpenTab()));
    }

    public function void(User $user, Order $order): bool
    {
        return $this->sameTenant($user, $order)
            && $this->sameStore($user, $order)
            && (in_array($user->role?->name, ['Owner', 'Manager', 'Supervisor', 'Admin'], true)
                || (bool) $user->role?->is_admin
                || (bool) $user->role?->hasPermission('can_void_order')
                || (bool) $user->role?->hasPermission('orders.void')
                || (bool) $user->role?->hasPermission('void.approve'));
    }

    public function refund(User $user, Order $order): bool
    {
        return $this->sameTenant($user, $order)
            && $this->sameStore($user, $order)
            && (in_array($user->role?->name, ['Owner', 'Manager', 'Supervisor', 'Admin'], true)
                || (bool) $user->role?->is_admin
                || (bool) $user->role?->hasPermission('can_refund_order')
                || (bool) $user->role?->hasPermission('orders.refund'));
    }

    public function requestReturn(User $user, Order $order): bool
    {
        return $user->is_active && $this->sameTenant($user, $order) && $user->canAccessStore((int) $order->store_id)
            && $this->matchesActiveCompany($order)
            && $user->rolesForStore($order->store_id)->contains(fn ($role): bool => $role->is_active
                && ($role->is_admin || in_array($role->name, ['Owner', 'Manager', 'Kasir', 'Cashier', 'Admin', 'Supervisor'], true)
                    || $role->hasPermission('orders.return') || $role->hasPermission('can_return_order')
                    || $role->hasPermission('orders.refund') || $role->hasPermission('can_refund_order')));
    }

    private function matchesActiveCompany(Order $order): bool
    {
        $activeCompanyId = app(TenantContext::class)->getCompanyId();
        if ($activeCompanyId === null) {
            return true;
        }

        $orderCompanyId = $order->company_id ?? Store::query()->where('tenant_id', $order->tenant_id)
            ->whereKey($order->store_id)->value('company_id');

        return $orderCompanyId === null || $orderCompanyId === $activeCompanyId;
    }

    public function return(User $user, Order $order): bool
    {
        return $this->sameTenant($user, $order)
            && $this->sameStore($user, $order)
            && (in_array($user->role?->name, ['Owner', 'Manager', 'Supervisor', 'Admin'], true)
                || (bool) $user->role?->is_admin
                || (bool) $user->role?->hasPermission('can_return_order')
                || (bool) $user->role?->hasPermission('orders.return')
                || $this->refund($user, $order));
    }
}
