<?php

namespace App\Livewire\Stocks;

use Livewire\Component;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\PaymentMethod;
use App\Services\Money;
use App\Services\PurchaseService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;

class StockShow extends Component
{
    #[Locked]
    public $product_id;
    #[Locked]
    public $purchaseId = null;
    #[Locked]
    public ?string $purchasePaymentToken = null;
    public $paid_amount = '';
    public $payment_method_id = null;
    public $payment_reference = '';

    public function mount($product_id) {
        $this->product_id = $product_id;
    }

    public function openSupplierPayment(int $id): void
    {
        abort_unless(auth()->user()->hasPermissionTo('stock:update'), 403);
        $purchase = Product::findOrFail($this->product_id)->productPurchases()->findOrFail($id);
        $this->resetValidation();
        $this->purchaseId = $purchase->id;
        $this->purchasePaymentToken = (string) Str::uuid();
        $this->paid_amount = Money::amount($purchase->balanceCents());
        $this->payment_method_id = null;
        $this->payment_reference = '';
    }

    public function closeSupplierPayment(): void
    {
        $this->reset(['purchaseId', 'purchasePaymentToken', 'paid_amount', 'payment_method_id', 'payment_reference']);
    }

    public function paySupplier(): void
    {
        abort_unless(auth()->user()->hasPermissionTo('stock:update'), 403);
        $this->validate([
            'purchaseId' => 'required|integer',
            'paid_amount' => 'required|numeric|decimal:0,2|min:0.01|max:99999999.99',
            'payment_method_id' => 'required|integer|exists:payment_methods,id',
            'payment_reference' => 'nullable|string|max:255',
        ]);

        DB::transaction(function () {
            $amount = Money::cents($this->paid_amount);
            $register = PurchaseService::registerForPayment($amount);
            $purchase = Product::findOrFail($this->product_id)->productPurchases()->lockForUpdate()->findOrFail($this->purchaseId);
            PurchaseService::recordPayment($purchase, $amount, (int) $this->payment_method_id, $this->payment_reference, $register, $this->purchasePaymentToken);
        }, 3);

        $this->closeSupplierPayment();
        session()->flash('success', __('Payment recorded.'));
    }

    public function render()
    {
        if (!auth()->user()->hasPermissionTo('stock:read')) {
            return view('includes.unauthorized');
        }

        $product = Product::with(['variations', 'category', 'brand', 'warranty', 'productPurchases.supplier', 'productPurchases.items', 'productPurchases.paymentMethod', 'productPurchases.createdBy', 'saleItems'])->findOrFail($this->product_id);
        $sale_ids = $product->saleItems->pluck('sale_id')->unique();

        return view('livewire.stocks.stock-show', [
            'product' => $product,
            'currencySymbol' => Shop::first()?->currency['symbol'] ?? '€',
            'paymentMethods' => PaymentMethod::where('is_active', true)->orderBy('sort_order')->get(),
            'sales' => Sale::with(['saleItems.product', 'saleItems.productVariation', 'customer', 'createdBy'])->whereIn('id', $sale_ids)->get(),
        ]);
    }
}
