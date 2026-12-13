<?php

namespace App\Modules\Sales\Models;

use App\Core\Traits\AssignsStore;
use App\Core\Traits\AssignsTenant;
use App\Core\Traits\HasUserRelation;
use App\Core\Traits\ScopedToStore;
use App\Core\Traits\ScopedToTenant;
use App\Enums\FulfillmentChannel;
use App\Enums\KitchenPrepStatus;
use App\Enums\PreparationStatus;
use App\Enums\ShippingDispatchStatus;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Inventory\Models\Modifier;
use App\Modules\Pricing\Models\Discount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Model OrderItem mengatur spesifikasi parsial dalam keranjang transaksi,
 * mencakup produk apa saja yang dibeli, quantitas, serta subtotal per itemnya.
 *
 * @property int $id
 * @property int $order_id
 * @property int $product_id
 * @property int $qty
 * @property int|float $order_price
 * @property int|float $order_subtotal
 * @property array<string, mixed>|null $options
 * @property string|null $notes
 * @property PreparationStatus $preparation_status
 * @property int|null $processed_by
 * @property int|null $tenant_id
 * @property int|null $store_id
 * @property numeric-string $hpp_snapshot
 * @property bool $hpp_snapshot_confirmed
 * @property numeric-string $item_discount_amount
 * @property numeric-string $allocated_order_discount_amount
 * @property numeric-string $net_line_total
 * @property int|null $product_variant_id
 * @property int|null $uom_id
 * @property int|null $item_discount_id
 */
class OrderItem extends Model
{
    use AssignsStore, AssignsTenant;
    use HasUserRelation;
    use ScopedToStore;
    use ScopedToTenant;

    /**
     * Kumpulan atribut pembentuk rincian pesanan.
     */
    protected $fillable = [
        'order_id',
        'product_id',
        'product_variant_id',
        'uom_id',
        'qty',
        'order_price',
        'order_subtotal',
        'options',
        'notes',
        'preparation_status',
        'fulfillment_channel',
        'kitchen_prep_status',
        'shipping_dispatch_status',
        'processed_by',
        'tenant_id',
        'store_id',
        'item_discount_id',
        'item_discount_amount',
        'allocated_order_discount_amount',
        'net_line_total',
        'product_name_snapshot',
        'sku_snapshot',
        'hpp_snapshot',
        'price_source',
        'applied_promotions_snapshot',
    ];

    /**
     * BARU: "options" disimpan sebagai JSON di database, tapi otomatis
     * di-decode jadi array PHP setiap kali diakses lewat Eloquent.
     */
    protected function casts(): array
    {
        return [
            'options' => 'array',
            'preparation_status' => PreparationStatus::class,
            'fulfillment_channel' => FulfillmentChannel::class,
            'kitchen_prep_status' => KitchenPrepStatus::class,
            'shipping_dispatch_status' => ShippingDispatchStatus::class,
            'item_discount_amount' => 'decimal:2',
            'allocated_order_discount_amount' => 'decimal:2',
            'net_line_total' => 'decimal:2',
            'hpp_snapshot' => 'decimal:2',
            'hpp_snapshot_confirmed' => 'boolean',
            'applied_promotions_snapshot' => 'array',
        ];
    }

    /**
     * Relasi (BelongsTo): Setiap Rincian selalu tertaut dengan Induk tagihannya (Pesanan).
     *
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * Relasi (BelongsTo): Diskon spesifik per baris produk jika ada.
     *
     * @return BelongsTo<Discount, $this>
     */
    public function itemDiscount(): BelongsTo
    {
        return $this->belongsTo(Discount::class, 'item_discount_id');
    }

    /**
     * Relasi (BelongsTo): Setiap baris rincian bertindak untuk mengambil acuan satu barang komoditas.
     *
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /**
     * Relasi (BelongsTo): Varian produk spesifik (jika ada) (ADR-01).
     *
     * @return BelongsTo<ProductVariant, $this>
     */
    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id')->withTrashed();
    }

    /**
     * Relasi (BelongsToMany): Modifier/Add-ons yang dipilih untuk item pesanan ini.
     *
     * @return BelongsToMany<Modifier, $this, OrderItemModifier>
     */
    public function modifiers(): BelongsToMany
    {
        return $this->belongsToMany(Modifier::class, 'order_item_modifiers')
            ->using(OrderItemModifier::class)
            ->withPivot('price_at_time', 'qty', 'tenant_id', 'store_id')
            ->withTimestamps();
    }

    /**
     * Relasi (BelongsTo): Pengguna (barista/dapur) yang memproses pesanan ini.
     */
    public function processedBy(): BelongsTo
    {
        return $this->belongsToUser('processed_by');
    }

    /**
     * Menghitung berapa menit berlalu sejak pesanan dibuat.
     */
    public function slaMinutesElapsed(): int
    {
        return (int) ($this->created_at?->diffInMinutes(now()) ?? 0);
    }

    /**
     * Menentukan level SLA (ok, warning, critical) berdasarkan waktu tunggu.
     */
    public function slaLevel(): string
    {
        $elapsed = $this->slaMinutesElapsed();
        $warning = config('pos.kds_sla_warning_minutes', 8);
        $critical = config('pos.kds_sla_critical_minutes', 15);

        if ($elapsed >= $critical) {
            return 'critical';
        }

        if ($elapsed >= $warning) {
            return 'warning';
        }

        return 'ok';
    }
}
