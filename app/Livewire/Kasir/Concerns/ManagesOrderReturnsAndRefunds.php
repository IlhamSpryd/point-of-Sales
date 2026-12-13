<?php

declare(strict_types=1);

namespace App\Livewire\Kasir\Concerns;

use App\Modules\Sales\Domain\Exceptions\ReturnEvidenceException;
use App\Modules\Sales\Models\Order;
use App\Modules\Sales\Models\OrderReturn;
use App\Modules\Sales\Models\OrderReturnItem;
use App\Modules\Sales\Models\PaymentRefund;
use App\Modules\Sales\Models\Shift;
use App\Modules\Sales\Services\ReturnEvidenceHoldService;
use App\Modules\Sales\Services\ReturnRefundService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

trait ManagesOrderReturnsAndRefunds
{
    // === RETURN & REFUND MODAL STATE ===
    public bool $showReturnModal = false;

    #[Locked]
    public ?int $returningOrderId = null;

    #[Locked]
    public ?string $returnRequestKey = null;

    #[Locked]
    public ?string $returnQuoteAmount = null;

    #[Locked]
    public ?string $returnReviewReference = null;

    #[Locked]
    public bool $returnHoldAudited = false;

    public array $returnItems = [];

    public array $refundAllocations = [];

    public string $returnReason = '';

    public string $returnSupervisorPin = '';

    public ?string $returnErrorMessage = null;

    public function openReturnModal(int $orderId): void
    {
        $order = $this->getOrderQuery()
            ->findOrFail($orderId);
        Gate::authorize('requestReturn', $order);
        $order->load(['orderItems' => fn ($query) => $query->forBranch($order->store_id)->with('product.ingredients')]);

        $this->returningOrderId = $orderId;
        $this->returnRequestKey = 'ret-'.Str::uuid();
        $this->returnItems = [];
        $returnedQuantities = OrderReturnItem::forBranch($order->store_id)
            ->whereIn('order_item_id', $order->orderItems->modelKeys())
            ->whereHas('orderReturn', fn ($query) => $query->allBranchesInTenant()->where('store_id', $order->store_id)
                ->where('order_id', $order->id)->where('status', OrderReturn::STATUS_COMPLETED))
            ->groupBy('order_item_id')->selectRaw('order_item_id, SUM(quantity_returned) AS quantity')->pluck('quantity', 'order_item_id');
        foreach ($order->orderItems as $item) {
            $alreadyReturned = (int) $returnedQuantities->get($item->id, 0);
            $remaining = max(0, (int) $item->qty - $alreadyReturned);
            $isRecipe = $item->product && $item->product->ingredients && $item->product->ingredients->isNotEmpty();

            $this->returnItems[$item->id] = [
                'order_item_id' => $item->id,
                'product_name' => $item->product->product_name ?? 'Produk',
                'original_qty' => (int) $item->qty,
                'already_returned_qty' => $alreadyReturned,
                'remaining_qty' => $remaining,
                'selected' => $remaining > 0,
                'qty' => $remaining,
                'disposition' => $isRecipe ? 'write_off_waste' : 'restock',
                'disposition_reason' => '',
                'is_recipe_product' => (bool) $isRecipe,
            ];
        }

        $this->returnReason = '';
        $this->returnSupervisorPin = '';
        $this->showReturnModal = true;
        $this->refreshReturnQuote($order);
    }

    public function updatedReturnItems(mixed $value, ?string $key = null): void
    {
        if ($this->returningOrderId !== null && $key !== null && preg_match('/^[0-9]+\.(?:qty|selected)$/D', $key)) {
            $order = $this->getOrderQuery()->findOrFail($this->returningOrderId);
            $this->refreshReturnQuote($order);
        }
    }

    private function refreshReturnQuote(Order $order): void
    {
        $this->returnQuoteAmount = null;
        $this->returnReviewReference = null;
        $this->returnHoldAudited = false;
        $this->refundAllocations = [];
        $this->returnErrorMessage = null;
        $items = array_filter($this->returnItems, static fn (array $item): bool => ! empty($item['selected']));
        if ($items === []) {
            return;
        }

        $quantities = array_map(static fn ($qty): int => filter_var($qty, FILTER_VALIDATE_INT) ?: 0, array_column($items, 'qty', 'order_item_id'));
        try {
            $quote = app(ReturnRefundService::class)->quoteRefund($order, $quantities, (int) Auth::id());
        } catch (ReturnEvidenceException $exception) {
            $this->showReturnEvidenceHold($order, $exception);

            return;
        } catch (\DomainException $exception) {
            $this->returnErrorMessage = $exception->getMessage();

            return;
        }

        $this->returnQuoteAmount = $quote['amount'];
        $this->refundAllocations = $quote['payments'];
        if ($quote['unallocated'] !== '0.00') {
            $this->returnErrorMessage = 'Pembayaran yang tersedia belum dapat menutup nilai retur. Periksa tender atau minta bantuan Finance.';
        }
    }

    public function closeReturnModal(): void
    {
        $this->showReturnModal = false;
        $this->returningOrderId = null;
        $this->returnRequestKey = null;
        $this->returnQuoteAmount = null;
        $this->returnReviewReference = null;
        $this->returnHoldAudited = false;
        $this->returnItems = [];
        $this->refundAllocations = [];
        $this->returnReason = '';
        $this->returnSupervisorPin = '';
        $this->returnErrorMessage = null;
    }

    public function processReturn(ReturnRefundService $returnRefundService): void
    {
        if ($this->returningOrderId === null || $this->returnRequestKey === null || $this->returnReviewReference !== null) {
            return;
        }

        $this->returnErrorMessage = null;
        $order = $this->getOrderQuery()->findOrFail($this->returningOrderId);
        Gate::authorize('requestReturn', $order);

        $selectedItems = collect($this->returnItems)->filter(fn ($item) => ! empty($item['selected']) && (int) $item['qty'] > 0)->values()->all();

        if (empty($selectedItems)) {
            $this->returnErrorMessage = 'Please select at least one item to return.';

            return;
        }

        foreach ($selectedItems as $item) {
            if (! empty($item['is_recipe_product']) && $item['disposition'] === 'restock') {
                $this->returnErrorMessage = "Restock Prohibited: Recipe-based F&B product ('{$item['product_name']}') cannot be restocked.";

                return;
            }
        }

        if (strlen(trim($this->returnReason)) < 5) {
            $this->returnErrorMessage = 'Return/refund reason must be at least 5 characters.';

            return;
        }

        if (empty($this->returnSupervisorPin)) {
            $this->returnErrorMessage = 'Supervisor PIN is required to authorize return/refund.';

            return;
        }

        $activeShift = Shift::forBranch((int) $order->store_id)
            ->where('status', 'open')
            ->first();

        $shiftId = $activeShift ? $activeShift->id : (int) $order->shift_id;

        $returnItemsInput = array_map(function ($item) {
            return [
                'order_item_id' => (int) $item['order_item_id'],
                'quantity' => filter_var($item['qty'], FILTER_VALIDATE_INT) ?: 0,
                'disposition' => $item['disposition'],
                'disposition_reason' => $item['disposition_reason'] ?? '',
            ];
        }, $selectedItems);

        $allocationsInput = [];
        foreach ($this->refundAllocations as $alloc) {
            if (preg_match('/^\d+(?:\.\d{1,2})?$/D', (string) $alloc['amount']) && bccomp((string) $alloc['amount'], '0', 2) > 0) {
                $isOverride = ($alloc['orig_method'] !== 'cash' && $alloc['refund_method'] === 'cash');
                $allocationsInput[] = [
                    'payment_id' => (int) $alloc['payment_id'],
                    'amount' => (string) $alloc['amount'],
                    'refund_method' => $alloc['refund_method'],
                    'is_method_override' => $isOverride,
                    'method_override_reason' => $alloc['method_override_reason'] ?? ($isOverride ? 'Cash Refund Exception' : null),
                ];
            }
        }

        if ($allocationsInput === [] && $this->returnQuoteAmount !== '0.00') {
            $this->returnErrorMessage = 'Refund amount must be greater than 0.';

            return;
        }

        try {
            $deviceId = $this->resolveActiveDeviceId(
                null,
                $order->created_by_device_id ? (int) $order->created_by_device_id : ($activeShift?->device_id ? (int) $activeShift->device_id : null),
                (int) $order->store_id,
                (int) $order->tenant_id
            );
            $orderReturn = $returnRefundService->createReturnAndRefund(
                $order,
                $returnItemsInput,
                $allocationsInput,
                $shiftId,
                $deviceId,
                (int) Auth::id(),
                $this->returnSupervisorPin,
                $this->returnReason,
                $this->returnRequestKey,
                requireFullValue: true,
            );

            $this->closeReturnModal();
            $message = match (true) {
                $orderReturn->getRefundAmount() === '0.00' => "Retur #{$orderReturn->return_number} dicatat tanpa pengembalian dana.",
                $orderReturn->refunds()->where('financial_status', PaymentRefund::FINANCIAL_UNSETTLED)->exists() => "Retur #{$orderReturn->return_number} dicatat. Refund menunggu konfirmasi provider.",
                default => "Return #{$orderReturn->return_number} and refund successfully processed.",
            };
            session()->flash('success', $message);
            $this->dispatch('toast', message: $message, type: 'success');
        } catch (ReturnEvidenceException $exception) {
            $this->showReturnEvidenceHold($order, $exception);
        } catch (\DomainException|ValidationException $e) {
            $this->returnErrorMessage = $e->getMessage();
        } catch (\Throwable $e) {
            Log::error('Process return failed: '.$e->getMessage(), ['exception' => $e]);
            $this->returnErrorMessage = __('common.alerts.operation_failed');
        }
    }

    private function showReturnEvidenceHold(Order $order, ReturnEvidenceException $exception): void
    {
        $this->returnQuoteAmount = null;
        $this->refundAllocations = [];
        $this->returnSupervisorPin = '';
        $this->returnReviewReference = $order->order_code;
        $this->returnErrorMessage = $exception->getMessage();
        $this->returnHoldAudited = app(ReturnEvidenceHoldService::class)->record($order, (int) Auth::id(), $exception);
    }
}
