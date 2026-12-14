<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductPurchaseItem extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['purchase_price' => 'decimal:2'];
}
