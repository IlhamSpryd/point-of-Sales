<?php

declare(strict_types=1);

namespace App\Modules\Sales\Domain\Services;

use App\Enums\PaymentStatusEnum;
use App\Modules\Sales\Domain\Exceptions\ReturnEvidenceException;
use App\Modules\Sales\Models\Order;
use App\Modules\Sales\Models\OrderItem;
use App\Modules\Sales\Models\OrderReturn;
use App\Modules\Sales\Models\Payment;
use App\Modules\Sales\Models\PaymentRefund;
use App\Modules\Sales\Models\SalesCreditNote;
use App\Platform\Money\Money;
use DomainException;
use Illuminate\Database\Eloquent\Collection;

class ReturnProportionCalculatorService
{
    /** @param Collection<int, Payment> $payments */
    public function assertCapturedPaymentTotal(Order $order, Collection $payments): void
    {
        $captured = Money::zero();
        foreach ($payments as $payment) {
            if ($payment->status === PaymentStatusEnum::Captured) {
                $captured = $captured->add(Money::fromDecimal((string) $payment->amount));
            }
        }
        if (! $captured->equals(Money::fromDecimal((string) $order->order_amount))) {
            throw new ReturnEvidenceException('conflicting_payment_evidence', 'Total pembayaran tercatat tidak cocok dengan nilai transaksi asli.');
        }
    }

    /**
     * Value a return from the original sale and committed returns. Call while holding the order lock.
     *
     * @param  Collection<int, OrderItem>  $orderItems  All original lines.
     * @param  array<int, int>  $quantities  New quantities, keyed by order item ID.
     * @return array{subtotal_returned: string, discount_reversed: string, tax_returned: string, service_charge_returned: string, net_refund_amount: string, return_type: string, pricing_evidence: string, lines: array<int, array{subtotal: string, discount: string}>}
     */
    public function calculateReturnProportions(Order $order, Collection $orderItems, array $quantities): array
    {
        $gross = Money::fromDecimal((string) $order->subtotal_amount)->minor;
        $discount = Money::fromDecimal((string) $order->discount_amount)->minor;
        $tax = Money::fromDecimal((string) $order->tax_amount)->minor;
        $service = Money::fromDecimal((string) $order->service_charge_amount)->minor;
        $total = Money::fromDecimal((string) $order->order_amount)->minor;
        $taxBase = Money::fromDecimal((string) ($order->dpp_amount ?? '0'))->minor;

        if (min($gross, $discount, $tax, $service, $total) < 0 || $discount > $gross
            || ($order->currency_code ?? 'IDR') !== 'IDR' || ! Money::fromDecimal($order->getRoundingAdjustment())->isZero()
            || ($taxBase !== 0 && $taxBase !== $gross - $discount)
            || $total !== $gross - $discount + $tax + $service) {
            throw new ReturnEvidenceException('unsupported_order_totals', 'Total transaksi asli tidak merekonsiliasi harga, diskon, pajak eksklusif, biaya layanan, dan pembulatan nol.');
        }

        if (! in_array($order->getRawOriginal('applied_promotions_summary'), [null, '[]'], true)
            || $orderItems->contains(static fn (OrderItem $item): bool => ! empty($item->applied_promotions_snapshot))) {
            throw new ReturnEvidenceException('unsupported_promotion', 'Aturan pembalikan promosi yang tercatat memerlukan pemeriksaan Finance.');
        }
        if ($order->sales_order_id !== null) {
            $sourceOrder = $order->salesOrder()->first();
            if ($sourceOrder === null || ! Money::fromDecimal((string) $sourceOrder->shipping_amount)->isZero()) {
                throw new ReturnEvidenceException('unsupported_shipping', 'Bukti atau perlakuan biaya kirim pesanan asal perlu diperiksa Finance.');
            }
        }

        $itemsById = $orderItems->keyBy('id');
        foreach ($quantities as $itemId => $quantity) {
            $item = $itemsById->get($itemId);
            if ($item === null || $quantity <= 0 || $quantity > $item->qty) {
                throw new DomainException('Return quantity exceeds remaining returnable quantity for the original item.');
            }
        }

        [$snapshots, $pricingEvidence] = $this->lineSnapshots($orderItems, $gross, $discount);
        $priorReturns = OrderReturn::query()->where('tenant_id', $order->tenant_id)->where('store_id', $order->store_id)
            ->where('order_id', $order->id)->whereNotIn('status', [OrderReturn::STATUS_REJECTED, OrderReturn::STATUS_CANCELLED])
            ->with(['returnItems' => static fn ($query) => $query->orderBy('id')->lockForUpdate()])
            ->orderBy('id')->lockForUpdate()->get();

        $used = [];
        $priorGross = 0;
        $priorTax = 0;
        $priorService = 0;
        $originalQuantity = $orderItems->sum('qty');
        $historicalDocumentAmounts = [];
        foreach ($priorReturns as $return) {
            if ($return->status !== OrderReturn::STATUS_COMPLETED) {
                throw new DomainException('Selesaikan permintaan retur yang masih terbuka sebelum membuat retur baru.');
            }

            $previousGross = 0;
            $previousDiscount = 0;
            foreach ($return->returnItems as $line) {
                $itemId = $line->order_item_id;
                $quantity = (int) $line->quantity_returned;
                if (! isset($snapshots[$itemId]) || $quantity <= 0 || $quantity > $snapshots[$itemId]['qty'] - ($used[$itemId] ?? 0)) {
                    throw new ReturnEvidenceException('conflicting_return_history', 'Retur terdahulu tidak cocok dengan item atau kuantitas penjualan asli.');
                }
                [$lineGross, $lineDiscount] = $this->takeUnits($snapshots[$itemId], $quantity, $used[$itemId] ?? 0);
                if ($lineGross !== Money::fromDecimal($line->line_writeoff_or_refund_amount)->minor
                    || $lineDiscount !== Money::fromDecimal($line->line_discount_reversed)->minor) {
                    throw new ReturnEvidenceException('conflicting_return_history', 'Retur terdahulu tidak cocok dengan rincian nilai item asli.');
                }
                $used[$itemId] = ($used[$itemId] ?? 0) + $quantity;
                $previousGross += $lineGross;
                $previousDiscount += $lineDiscount;
            }

            // Preserve issued amounts. A historical header that does not agree with these lines needs reconciliation.
            if ($return->returnItems->isEmpty() || $previousGross !== Money::fromDecimal($return->subtotal_returned)->minor
                || $previousDiscount !== Money::fromDecimal($return->discount_reversed)->minor) {
                throw new ReturnEvidenceException('conflicting_return_history', 'Retur terdahulu tidak cocok dengan alokasi item asli.');
            }
            $eventTax = Money::fromDecimal($return->tax_returned)->minor;
            $eventService = Money::fromDecimal($return->service_charge_returned)->minor;
            $eventAmount = Money::fromDecimal($return->total_refundable_amount)->minor;
            $entitlement = $previousGross - $previousDiscount + $eventTax + $eventService;
            $priorGross += $previousGross;
            $wasFullReturn = array_sum($used) === $originalQuantity;
            if ($eventTax !== $this->remainingHeaderShare($tax, $priorTax, $priorGross, $gross, $wasFullReturn)
                || $eventService !== $this->remainingHeaderShare($service, $priorService, $priorGross, $gross, $wasFullReturn)
                || $eventAmount < 0 || $eventAmount > $entitlement) {
                throw new ReturnEvidenceException('conflicting_return_history', 'Komponen nilai retur terdahulu tidak cocok dengan hak refund berdasarkan penjualan asli.');
            }
            $historicalDocumentAmounts[$return->id] = $eventAmount;
            $priorTax += $eventTax;
            $priorService += $eventService;
        }

        $this->verifyHistoricalDocuments($order, $historicalDocumentAmounts);

        $lines = [];
        $returnedGross = 0;
        $reversedDiscount = 0;
        foreach ($quantities as $id => $quantity) {
            [$lineGross, $lineDiscount] = $this->takeUnits($snapshots[$id], $quantity, $used[$id] ?? 0);
            $used[$id] = ($used[$id] ?? 0) + $quantity;
            $returnedGross += $lineGross;
            $reversedDiscount += $lineDiscount;
            $lines[$id] = ['subtotal' => $this->decimal($lineGross), 'discount' => $this->decimal($lineDiscount)];
        }

        $isFull = array_sum($used) === $originalQuantity;
        $cumulativeGross = $priorGross + $returnedGross;
        $returnedTax = $this->remainingHeaderShare($tax, $priorTax, $cumulativeGross, $gross, $isFull);
        $returnedService = $this->remainingHeaderShare($service, $priorService, $cumulativeGross, $gross, $isFull);

        return [
            'subtotal_returned' => $this->decimal($returnedGross),
            'discount_reversed' => $this->decimal($reversedDiscount),
            'tax_returned' => $this->decimal($returnedTax),
            'service_charge_returned' => $this->decimal($returnedService),
            'net_refund_amount' => $this->decimal($returnedGross - $reversedDiscount + $returnedTax + $returnedService),
            'return_type' => $isFull ? OrderReturn::TYPE_FULL : OrderReturn::TYPE_PARTIAL,
            'pricing_evidence' => $pricingEvidence,
            'lines' => $lines,
        ];
    }

    /**
     * @param  Collection<int, OrderItem>  $items
     * @return array{array<int, array{qty: int, gross: int, discount: int}>, string}
     */
    private function lineSnapshots(Collection $items, int $orderGross, int $orderDiscount): array
    {
        $snapshots = [];
        $evidence = $orderDiscount === 0 ? 'header_proves_zero_discount' : 'recorded_line_discounts';
        $uncorroboratedCount = 0;
        $uncorroboratedGross = 0;
        $uncorroboratedDiscount = 0;
        foreach ($items as $item) {
            $gross = Money::fromDecimal((string) $item->order_subtotal)->minor;
            $unitPrice = Money::fromDecimal((string) $item->order_price)->minor;
            $itemDiscount = Money::fromDecimal((string) ($item->item_discount_amount ?? '0'))->minor;
            $orderAllocation = Money::fromDecimal((string) ($item->allocated_order_discount_amount ?? '0'))->minor;
            $discount = $itemDiscount + $orderAllocation;
            $net = Money::fromDecimal((string) ($item->net_line_total ?? '0'))->minor;

            // A legacy header discount has only one possible recipient when the order has one line.
            if ($items->count() === 1 && $net === 0 && $discount < $orderDiscount) {
                $discount = $orderDiscount;
                $evidence = 'single_line_original_header';
            }
            if ($item->qty <= 0 || min($unitPrice, $itemDiscount, $orderAllocation, $net) < 0
                || $gross !== $unitPrice * $item->qty || $discount > $gross || ($net !== 0 && $net !== $gross - $discount)) {
                throw new ReturnEvidenceException('conflicting_line_evidence', 'Snapshot harga atau diskon item tidak konsisten dengan nilai bersih yang tercatat.');
            }
            // Zero is the legacy column default. Only a positive net can independently corroborate the discount.
            if ($net === 0 && $gross > 0) {
                $uncorroboratedCount++;
                $uncorroboratedGross += $gross;
                $uncorroboratedDiscount += $discount;
            }
            $snapshots[$item->id] = ['qty' => $item->qty, 'gross' => $gross, 'discount' => $discount];
        }
        if ($snapshots === [] || array_sum(array_column($snapshots, 'gross')) !== $orderGross
            || array_sum(array_column($snapshots, 'discount')) !== $orderDiscount) {
            throw new ReturnEvidenceException('missing_line_allocation', 'Alokasi harga atau diskon per item tidak lengkap untuk retur otomatis: rincian tidak menjumlah ke total transaksi asli.');
        }

        if ($items->count() > 1 && $orderDiscount > 0 && $uncorroboratedCount > 0) {
            if ($uncorroboratedCount > 1 && $uncorroboratedDiscount > 0 && $uncorroboratedDiscount < $uncorroboratedGross) {
                throw new ReturnEvidenceException('unverified_line_allocation', 'Total diskon cocok, tetapi nilai bersih historis belum membuktikan pembagian diskon antaritem.');
            }
            $evidence = 'header_proves_remaining_allocation';
        }

        return [$snapshots, $evidence];
    }

    /** @param array<int, int> $unmatchedAmounts */
    private function verifyHistoricalDocuments(Order $order, array $unmatchedAmounts): void
    {
        $returnIds = array_keys($unmatchedAmounts);
        $refunds = PaymentRefund::query()->where('store_id', $order->store_id)
            ->where(fn ($query) => $query->where('order_id', $order->id)->orWhereIn('order_return_id', $returnIds))
            ->orderBy('id')->lockForUpdate()->get(['order_return_id', 'order_id', 'amount']);
        $creditNotes = SalesCreditNote::withTrashed()->where('store_id', $order->store_id)
            ->where(fn ($query) => $query->where('origin_order_id', $order->id)->orWhereIn('order_return_id', $returnIds))
            ->orderBy('id')->lockForUpdate()->get(['order_return_id', 'origin_order_id', 'total_amount']);

        foreach ([$refunds, $creditNotes] as $documents) {
            foreach ($documents as $document) {
                $returnId = $document->order_return_id;
                $originOrderId = $document instanceof PaymentRefund ? $document->order_id : $document->origin_order_id;
                $amount = Money::fromDecimal((string) ($document instanceof PaymentRefund ? $document->amount : $document->total_amount))->minor;
                if ($returnId === null || ! isset($unmatchedAmounts[$returnId]) || $originOrderId !== $order->id
                    || $amount < 0 || $amount > $unmatchedAmounts[$returnId]) {
                    throw new ReturnEvidenceException('conflicting_return_history', 'Refund atau nota kredit terdahulu tidak dapat direkonsiliasi dengan hak refund retur aslinya.');
                }
                $unmatchedAmounts[$returnId] -= $amount;
            }
        }
        if (array_sum($unmatchedAmounts) !== 0) {
            throw new ReturnEvidenceException('conflicting_return_history', 'Nilai retur terdahulu tidak cocok dengan dokumen refund atau nota kredit yang tersimpan.');
        }
    }

    /**
     * @param  array{qty: int, gross: int, discount: int}  $line
     * @return array{int, int}
     */
    private function takeUnits(array $line, int $quantity, int $used): array
    {
        if ($quantity <= 0 || $quantity > $line['qty'] - $used) {
            throw new DomainException('Return quantity exceeds remaining returnable quantity for the original item.');
        }

        // Same remainder order as Money::allocate(), without building an entry for every sold unit.
        $share = static function (int $amount) use ($line, $quantity, $used): int {
            $remainder = $amount % $line['qty'];

            return intdiv($amount, $line['qty']) * $quantity + min($remainder, $used + $quantity) - min($remainder, $used);
        };

        return [$share($line['gross']), $share($line['discount'])];
    }

    private function remainingHeaderShare(int $amount, int $alreadyReturned, int $cumulativeGross, int $gross, bool $isFull): int
    {
        if ($isFull) {
            return $amount - $alreadyReturned;
        }
        if ($gross === 0) {
            return 0;
        }

        $target = (int) bcdiv(bcmul((string) $amount, (string) $cumulativeGross, 0), (string) $gross, 0);

        return max(0, $target - $alreadyReturned);
    }

    private function decimal(int $minor): string
    {
        return (new Money($minor))->toDecimal();
    }
}
