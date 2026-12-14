<?php

namespace App\Livewire\Stocks;

use Livewire\Component;
use App\Models\Category;
use App\Models\Brand;
use App\Models\Supplier;
use App\Models\Warranty;
use App\Models\Product;
use App\Models\Attribute;
use App\Models\ProductVariation;
use App\Models\PaymentMethod;
use App\Services\PurchaseService;
use App\Services\Money;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AddToStock extends Component
{
    public $productAttributes = [
        ['name' => '','values' => '']
    ];
    public $productAttributesOld = [
        ['name' => '','values' => '']
    ];

    public $identifier;

    public $name;
    public $description;
    public $category_id = null;
    public $brand_id = null;
    public $warranty_id = null;
    public $model_no;
    public $serial_no;
    public $sku;
    public $price;
    public $purchase_price;
    public $current_quantity;
    public $quantity;
    public $remark;
    public $status = 1;
    public $supplier_id = null;
    public $purchase_date;
    public $payment_method_id;
    public $payment_reference;
    public $paid_amount = 0;

    // helper property
    public $attribute_readonly_index = 0;
    public $has_variations = false;
    public $selected_variation_id = null;
    public $variations = [];

    protected $rules = [
        'purchase_price' => 'required|numeric|decimal:0,2|min:0|max:99999999.99',
        'quantity' => 'required|integer|min:0',
        'supplier_id' => 'nullable|integer|exists:suppliers,id',
        'purchase_date' => 'required|date_format:Y-m-d',
        'payment_method_id' => 'nullable|exists:payment_methods,id',
        'payment_reference' => 'nullable|string|max:255',
        'paid_amount' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
        'variations' => 'array',
        'variations.*.id' => 'required|integer|distinct',
        'variations.*.add_quantity' => 'nullable|integer|min:0',
        'variations.*.add_purchase_price' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
        'variations.*.supplier_id' => 'nullable|integer|exists:suppliers,id',
        'productAttributes' => 'nullable|array',
        'productAttributes.*' => 'nullable|array',
        'productAttributes.*.name' => 'nullable|string|max:100',
        'productAttributes.*.values' => 'required_with:productAttributes.*.name|string|max:255',
    ];

    protected $messages = [
        'productAttributes.*.values.required_with' => 'The values field is required when the attribute name is provided.',
        'productAttributes.*.values.*.string' => 'Each value must be a valid string.',
        'productAttributes.*.name.string' => 'The attribute name must be a valid string.',
    ];

    public function mount() {
        $this->purchase_date = date('Y-m-d');
    }

    public function findProduct() {
        $product = Product::findBySkuSerialOrModel($this->identifier);
        if (!$product) {
            return session()->flash('success', 'Not found!');
        }

        $this->has_variations = (bool) $product->has_variations;
        $this->variations = $product->variations()->orderBy('variation_name')->get()->map(function ($variation) {
            return array_merge($variation->toArray(), [
                'add_quantity' => 0,
                'add_purchase_price' => $variation->purchase_price,
                'supplier_id' => $variation->supplier_id
            ]);
        })->toArray();
        $this->selected_variation_id = $product->matchedVariation?->id;
        $latestPurchase = $product->productPurchases()->latest('created_at')->first();

        $this->fill([
            'name' => $product->name,
            'description' => $product->description,
            'category_id' => $product->category_id,
            'brand_id' => $product->brand_id,
            'warranty_id' => $product->warranty_id,
            'model_no' => $product->model_no,
            'serial_no' => $product->serial_no,
            'sku' => $product->sku,
            'price' => $product->price,
            'purchase_price' => $product->purchase_price,
            'quantity' => 0,
            'current_quantity' => $product->quantity,
            'remark' => $product->remark,
            'status' => $product->status,
            'supplier_id' => $latestPurchase?->supplier_id ?? $product->supplier_id,
            'purchase_date' => $latestPurchase?->purchase_date?->format('Y-m-d') ?? date('Y-m-d'),
            'productAttributesOld' => Collect($product->attributes_and_values)->map(fn($att) => [ 'name' => $att['name'], 'values' => implode(',', $att['values'])])->toArray(),
        ]);

        if ($product->matchedVariation) {
            $this->price = $product->matchedVariation->price;
            $this->current_quantity = $product->matchedVariation->quantity;
        }
    }
    
    public function updatedSelectedVariationId($variationId)
    {
        $variation = collect($this->variations)->firstWhere('id', (int) $variationId);
        if ($variation) {
            $this->price = $variation['price'];
            $this->current_quantity = $variation['quantity'];
        }
    }

    public function create()
    {
        abort_unless(auth()->user()->hasPermissionTo('stock:create'), 403);
        $validated = $this->validate();
        $matched = Product::findBySkuSerialOrModel($this->identifier);
        if (!$matched) {
            throw ValidationException::withMessages(['identifier' => __('Select a product before receiving stock.')]);
        }

        DB::transaction(function () use ($matched, $validated) {
            $register = PurchaseService::registerForPayment(Money::cents($validated['paid_amount'] ?? 0));
            $product = Product::lockForUpdate()->findOrFail($matched->id);
            $supplierId = ($validated['supplier_id'] ?? null) ?: null;
            $lines = [];
            if ($product->has_variations) {
                $variations = $product->variations()->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                foreach ($validated['variations'] ?? [] as $row) {
                    $quantity = (int) ($row['add_quantity'] ?? 0);
                    if ($quantity === 0) {
                        continue;
                    }
                    $variation = $variations->get($row['id']);
                    if (!$variation) {
                        throw ValidationException::withMessages(['variations' => __('A variation no longer belongs to this product.')]);
                    }
                    $cost = filled($row['add_purchase_price'] ?? null) ? $row['add_purchase_price'] : $variation->purchase_price;
                    $rowSupplierId = ($row['supplier_id'] ?? null) ?: $supplierId ?: $variation->supplier_id;
                    $variation->increment('quantity', $quantity, ['purchase_price' => $cost, 'supplier_id' => $rowSupplierId]);
                    $lines[] = [
                        'product_variation_id' => $variation->id,
                        'supplier_id' => $rowSupplierId,
                        'description' => $variation->variation_name,
                        'quantity' => $quantity,
                        'purchase_price' => $cost,
                    ];
                }
            } elseif ($validated['quantity'] > 0) {
                $lines[] = [
                    'supplier_id' => $supplierId,
                    'description' => $product->name,
                    'quantity' => (int) $validated['quantity'],
                    'purchase_price' => $validated['purchase_price'],
                ];
            }

            if (!$lines) {
                throw ValidationException::withMessages([
                    $product->has_variations ? 'variations' : 'quantity' => __('Enter a quantity to receive.'),
                ]);
            }

            $attributes = collect($product->attributes_and_values)->keyBy('name');
            $newAttributes = collect($validated['productAttributes'] ?? [])
                ->filter(fn ($attribute) => filled($attribute['name'] ?? null))
                ->map(function ($attribute) use ($attributes) {
                    $name = strtolower(trim($attribute['name']));
                    $values = array_values(array_filter(array_map('trim', explode(',', strtolower($attribute['values'])))));
                    $attributes[$name] = ['name' => $name, 'values' => array_values(array_unique(array_merge($attributes[$name]['values'] ?? [], $values)))];
                    return ['name' => $name, 'values' => $values];
                })->values()->all();
            $quantity = array_sum(array_column($lines, 'quantity'));
            $product->update([
                'quantity' => $product->quantity + $quantity,
                'attributes_and_values' => $attributes->values()->all(),
                'purchase_price' => $product->has_variations ? $product->purchase_price : $validated['purchase_price'],
                'updated_by' => auth()->id(),
            ]);

            PurchaseService::recordReceipt($product, $lines, $validated + [
                'sale_price' => $product->price,
                'attributes_and_values' => $newAttributes,
            ], $register);

            AuditLogger::log('added_to_stock', __('Received :qty units for :name.', ['qty' => $quantity, 'name' => $product->name]), $product, [
                'added_qty' => $quantity,
                'new_total_qty' => $product->quantity,
            ]);
        }, 3);

        $this->findProduct();
        $this->reset(['paid_amount', 'payment_method_id', 'payment_reference']);
        session()->flash('success', __('Added to stock.'));
    }

    public function addAttributeField() {
        $this->productAttributes[] = [
            'name' => '',
            'value' => '',
        ];
    }
    public function deleteAttributeField($index) {
        unset($this->productAttributes[$index]);
        $this->productAttributes = array_values($this->productAttributes);
    }

    public function addAttribute() {
        
    }

    public function render()
    {
        if (!auth()->user()->hasPermissionTo('stock:create')) {
            return view('includes.unauthorized');
        }

        return view('livewire.stocks.add-to-stock', [
            'categories' => Category::all(),
            'brands' => Brand::all(),
            'suppliers' => Supplier::all(),
            'paymentMethods' => PaymentMethod::where('is_active', true)->orderBy('sort_order')->get(),
            'warranties' => Warranty::all(),
        ]);
    }
}
