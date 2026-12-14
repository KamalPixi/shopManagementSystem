<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Services\Money;
use App\Services\SaleReceiptAmounts;

class SaleItem extends Model
{
    protected $guarded = [];
    public $timestamps = false;

    public $casts = [
        'purchase_price' => 'decimal:2',
        'price' => 'decimal:2',
        'total' => 'decimal:2',
        'vat_amount' => 'decimal:2',
        'profit' => 'decimal:2',
        'is_vatable' => 'boolean',
        'show_warranty_on_receipt' => 'boolean',
        'show_serial_on_receipt' => 'boolean',
        'attributes_and_values' => 'array',
    ];

    public static function checkoutAttributes(array $item, bool $deductVat): array
    {
        $cost = Money::cents($item['historical_cost'] ?? $item['current_purchase_price'] ?? $item['purchase_price'] ?? 0);
        $profit = Money::cents($item['total']) - $cost * (int) $item['quantity']
            - ($deductVat ? Money::cents($item['vat_amount']) : 0);

        return [
            'product_id' => $item['product_id'] ?? null,
            'product_variation_id' => $item['product_variation_id'] ?? null,
            'category_id' => $item['category_id'],
            'item_name' => $item['item_name'],
            'warranty_id' => ($item['warranty_id'] ?? null) ?: null,
            'warranty_description' => ($item['warranty_description'] ?? null) ?: null,
            'attributes_and_values' => $item['attributes_and_values'] ?? [],
            'quantity' => $item['quantity'],
            'purchase_price' => Money::amount($cost),
            'price' => $item['price'],
            'discount' => $item['discount'],
            'total' => $item['total'],
            'vat_amount' => $item['vat_amount'],
            'profit' => Money::amount($profit),
            'is_vatable' => !empty($item['is_vatable']),
            'show_warranty_on_receipt' => !empty($item['show_warranty_on_receipt']),
            'show_serial_on_receipt' => !empty($item['show_serial_on_receipt']),
        ];
    }

    public function product() {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function productVariation() {
        return $this->belongsTo(ProductVariation::class, 'product_variation_id');
    }

    public function sale() {
        return $this->belongsTo(Sale::class, 'sale_id');
    }

    public function warranty() {
        return $this->belongsTo(Warranty::class, 'warranty_id');
    }

    public function category() {
        return $this->belongsTo(Category::class, 'category_id');
    }

    public function getEffectiveCategoryAttribute(): ?Category
    {
        return $this->category ?: $this->product?->category;
    }

    public function getCategoryNameAttribute(): string
    {
        return $this->category?->name ?? ($this->product?->category?->name ?? 'Uncategorized');
    }

    public function getNameAttribute()
    {
        return $this->item_name ?: ($this->product?->name ?? 'Item');
    }

    public function getCalculatedProfit(?bool $deductVat = null, ?float $gstPercent = null): float
    {
        if ($deductVat === null) {
            $shop = Shop::first();
            $deductVat = (bool) ($shop?->settings['deduct_vat_from_profit'] ?? false);
            $gstPercent = (float) ($shop?->gst_percent ?? 0);
        } elseif ($gstPercent === null && $deductVat) {
            $gstPercent = (float) (Shop::first()?->gst_percent ?? 0);
        }

        $price = (float) ($this->price ?? 0);
        $cost = (float) ($this->purchase_price ?? 0);
        $qty = (int) ($this->quantity ?? 1);
        $discount = (float) ($this->discount ?? 0);

        $grossProfit = (($price - $cost) * $qty) - $discount;

        if ($deductVat && $this->is_vatable) {
            $vat = $this->vat_amount;
            if ($vat === null && $this->sale) {
                $items = $this->sale->saleItems->keyBy('id');
                $index = $items->keys()->search($this->id);
                $vat = SaleReceiptAmounts::forSale($this->sale)[$index]['vat'] ?? 0;
            }
            $vat ??= round((float) ($this->total ?? 0) * (($gstPercent ?? 0) / 100), 2);
            return round($grossProfit - $vat, 2);
        }

        return round($grossProfit, 2);
    }
}
