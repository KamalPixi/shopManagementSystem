<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Services\Money;

class ProductPurchase extends Model
{
    protected $guarded = [];

    protected $casts = [
        'purchase_price' => 'decimal:2',
        'total_cost' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'sale_price' => 'decimal:2',
        'purchase_date' => 'date',
        'attributes_and_values' => 'array',
    ];

    public function items()
    {
        return $this->hasMany(ProductPurchaseItem::class);
    }

    public function movements()
    {
        return $this->hasMany(MoneyMovement::class);
    }

    public function totalCents(): int
    {
        return $this->total_cost !== null ? Money::cents($this->total_cost) : Money::cents($this->purchase_price) * (int) $this->quantity;
    }

    public function balanceCents(): int
    {
        return $this->totalCents() - Money::cents($this->paid_amount);
    }

    public function supplier() {
        return $this->belongsTo(Supplier::class);
    }
    
    public function createdBy() {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function paymentMethod() {
        return $this->belongsTo(PaymentMethod::class);
    }
}
