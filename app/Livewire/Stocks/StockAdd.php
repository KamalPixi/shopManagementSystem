<?php

namespace App\Livewire\Stocks;

use Livewire\Component;
use App\Models\Category;
use App\Models\Brand;
use App\Models\Supplier;
use App\Models\Warranty;
use App\Models\Product;
use App\Models\ProductVariation;
use App\Models\PaymentMethod;
use App\Services\AuditLogger;
use App\Services\VariationGenerator;
use App\Services\PurchaseService;
use App\Services\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockAdd extends Component
{
    use ValidatesSerialNumbers;
    public $productAttributes = [
        ['name' => '','values' => '']
    ];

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
    public $quantity = 1;
    public $remark;
    public $status = 1;
    public $supplier_id = null;
    public $purchase_date;
    public $payment_method_id;
    public $payment_reference;
    public $paid_amount = 0;

    // New requested fields
    public $is_vatable = 0; // 1 = VATable, 0 = Non-VATable
    public $low_stock_threshold = null; // null uses shop default
    public $has_variations = false;
    public $variations = [];

    // Suggestions for Product Name and Variation Title
    public $name_suggestions = [];
    public $show_name_suggestions = false;
    public $variation_suggestions = [];
    public $active_variation_suggestion_index = null;

    protected function rules()
    {
        $rules = [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'category_id' => 'nullable|integer|exists:categories,id',
            'brand_id' => 'nullable|integer|exists:brands,id',
            'warranty_id' => 'nullable|integer|exists:warranties,id',
            'model_no' => 'nullable|string|max:100',
            'serial_no' => 'nullable|string|max:100',
            'sku' => 'required|string|max:100|unique:products,sku',
            'price' => $this->has_variations ? 'nullable|numeric|min:0' : 'required|numeric|min:0',
            'purchase_price' => $this->has_variations ? 'nullable|numeric|min:0' : 'required|numeric|min:0',
            'quantity' => $this->has_variations ? 'nullable|integer|min:0' : 'required|integer|min:0',
            'is_vatable' => 'present|boolean',
            'low_stock_threshold' => 'nullable|integer|min:0',
            'has_variations' => 'boolean',
            'remark' => 'nullable|string|max:255',
            'status' => 'nullable|numeric|in:0,1',
            'supplier_id' => 'nullable|integer|exists:suppliers,id',
            'purchase_date' => 'nullable|date_format:Y-m-d',
            'payment_method_id' => 'nullable|exists:payment_methods,id',
            'payment_reference' => 'nullable|string|max:255',
            'paid_amount' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
            'productAttributes' => 'nullable|array',
            'productAttributes.*' => 'nullable|array',
            'productAttributes.*.name' => 'nullable|string|max:100',
            'productAttributes.*.values' => 'required_with:productAttributes.*.name|string|max:255',
        ];

        if ($this->has_variations) {
            $rules['variations'] = 'required|array|min:1';
            $rules['variations.*.variation_name'] = 'required|string|max:255';
            $rules['variations.*.supplier_id'] = 'nullable|integer|exists:suppliers,id';
            $rules['variations.*.sku'] = 'nullable|string|max:100';
            $rules['variations.*.serial_no'] = 'nullable|string|max:100';
            $rules['variations.*.price'] = 'required|numeric|min:0';
            $rules['variations.*.purchase_price'] = 'nullable|numeric|min:0';
            $rules['variations.*.quantity'] = 'required|integer|min:0';
            $rules['variations.*.low_stock_threshold'] = 'nullable|integer|min:0';
        }

        return $rules;
    }

    public function mount() {
        $this->purchase_date = date('Y-m-d');
        $this->is_vatable = 0;
    }

    public function addVariationField()
    {
        $this->variations[] = [
            'variation_name' => '',
            'supplier_id' => $this->supplier_id ?: null,
            'sku' => '',
            'serial_no' => '',
            'price' => $this->price ?: 0,
            'purchase_price' => $this->purchase_price ?: 0,
            'quantity' => 1,
            'low_stock_threshold' => $this->low_stock_threshold,
        ];
    }

    public function deleteVariationField($index)
    {
        unset($this->variations[$index]);
        $this->variations = array_values($this->variations);
        if ($this->active_variation_suggestion_index === $index) {
            $this->active_variation_suggestion_index = null;
            $this->variation_suggestions = [];
        }
    }

    public function updatedName($value)
    {
        $trimmed = trim((string) $value);
        if (mb_strlen($trimmed) >= 1) {
            $this->name_suggestions = Product::where('name', 'like', '%' . $trimmed . '%')
                ->distinct()
                ->orderBy('name')
                ->limit(8)
                ->pluck('name')
                ->toArray();
            $this->show_name_suggestions = count($this->name_suggestions) > 0;
        } else {
            $this->name_suggestions = [];
            $this->show_name_suggestions = false;
        }
    }

    public function showNameHistorySuggestions()
    {
        $trimmed = trim((string) $this->name);
        $query = Product::query()
            ->whereNotNull('name')
            ->where('name', '!=', '');

        if ($trimmed !== '') {
            $query->where('name', 'like', '%' . $trimmed . '%');
        }

        $this->name_suggestions = $query
            ->distinct()
            ->orderBy('name')
            ->limit(10)
            ->pluck('name')
            ->toArray();

        $this->show_name_suggestions = count($this->name_suggestions) > 0;
    }

    public function selectNameSuggestion($selectedName)
    {
        $this->name = $selectedName;
        $this->name_suggestions = [];
        $this->show_name_suggestions = false;
    }

    public function hideNameSuggestions()
    {
        $this->show_name_suggestions = false;
    }

    public function showVariationHistorySuggestions($index)
    {
        $currentValue = trim((string) ($this->variations[$index]['variation_name'] ?? ''));
        $this->active_variation_suggestion_index = $index;

        $query = ProductVariation::query()
            ->whereNotNull('variation_name')
            ->where('variation_name', '!=', '');

        if ($currentValue !== '') {
            $query->where('variation_name', 'like', '%' . $currentValue . '%');
        }

        $this->variation_suggestions = $query
            ->distinct()
            ->orderBy('variation_name')
            ->limit(10)
            ->pluck('variation_name')
            ->toArray();
    }

    public function updatedVariations($value, $key)
    {
        // Check if updating variation_name
        if (str_ends_with($key, '.variation_name')) {
            $parts = explode('.', $key);
            $index = (int) $parts[0];
            $trimmed = trim((string) $value);

            $this->active_variation_suggestion_index = $index;

            $query = ProductVariation::query()
                ->whereNotNull('variation_name')
                ->where('variation_name', '!=', '');

            if ($trimmed !== '') {
                $query->where('variation_name', 'like', '%' . $trimmed . '%');
            }

            $this->variation_suggestions = $query
                ->distinct()
                ->orderBy('variation_name')
                ->limit(10)
                ->pluck('variation_name')
                ->toArray();
        }
    }

    public function selectVariationSuggestion($index, $selectedTitle)
    {
        if (isset($this->variations[$index])) {
            $this->variations[$index]['variation_name'] = $selectedTitle;
        }
        $this->variation_suggestions = [];
        $this->active_variation_suggestion_index = null;
    }

    public function hideVariationSuggestions()
    {
        $this->variation_suggestions = [];
        $this->active_variation_suggestion_index = null;
    }

    public function updatedHasVariations()
    {
        if ($this->has_variations && empty($this->variations)) {
            // Check if attributes exist to generate from, otherwise add 1 empty row
            $validAttributes = collect($this->productAttributes)->filter(fn($a) => !empty(trim($a['name'] ?? '')) && !empty(trim($a['values'] ?? '')));
            if ($validAttributes->count() > 0) {
                $this->generateVariationsFromAttributes();
            } else {
                $this->addVariationField();
            }
        }
    }

    /**
     * Option B: Generate / Combine variations automatically from entered attributes
     */
    public function generateVariationsFromAttributes()
    {
        $generatedDefinitions = VariationGenerator::generate($this->productAttributes);
        if (empty($generatedDefinitions)) {
            session()->flash('variation_error', __('Please enter at least one attribute with values (e.g. Color: Black, Blue) before generating variations.'));
            return;
        }

        $existingMap = [];
        foreach ($this->variations as $variation) {
            $attributes = $variation['attributes_and_values'] ?? [];
            $key = $attributes ? implode('|', array_map(fn ($pair) => strtolower(trim($pair['name'] ?? '')) . '=' . strtolower(trim($pair['value'] ?? '')), $attributes)) : strtolower(trim($variation['variation_name'] ?? ''));
            if ($key !== '') {
                $existingMap[$key] = $variation;
                if (!empty($variation['variation_name'])) $existingMap['name:' . strtolower(trim($variation['variation_name']))] = $variation;
            }
        }

        $generated = [];
        $baseSku = trim((string) ($this->sku ?? ''));
        foreach ($generatedDefinitions as $index => $definition) {
            $existing = $existingMap[$definition['key']] ?? $existingMap['name:' . strtolower($definition['name'])] ?? null;
            if (!$existing) {
                $suffix = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $definition['name']), 0, 12));
                $existing = [
                    'id' => null, 'variation_name' => $definition['name'],
                    'supplier_id' => $this->supplier_id ?: null,
                    'sku' => $baseSku ? $baseSku . '-' . ($suffix ?: ($index + 1)) : '',
                    'serial_no' => '', 'price' => $this->price ?: 0,
                    'purchase_price' => $this->purchase_price ?: 0, 'quantity' => 1,
                    'low_stock_threshold' => $this->low_stock_threshold,
                ];
            }
            $existing['variation_name'] = $definition['name'];
            $existing['attributes_and_values'] = $definition['attributes'];
            $generated[] = $existing;
        }

        $this->variations = $generated;
        session()->flash('variation_success', __(':count variations generated from attributes.', ['count' => count($generated)]));
    }

    public function clearVariations()
    {
        $this->variations = [];
    }

    public function create() {
        abort_unless(auth()->user()->hasPermissionTo('stock:create'), 403);
        $this->validateSerialNumbers();
        $validated = $this->validate();

        $attributeArray = collect($this->productAttributes)->map(function ($att) {
            $values = collect(explode(',', strtolower($att['values'] ?? '')))
            ->filter(fn($v) => !empty($v))
            ->toArray();

            return [
                'name' => strtolower($att['name'] ?? ''),
                'values' => $values,
            ];
        })->filter(fn($a) => !empty($a['name']))->values()->toArray();
        
        // If variations are present, calculate total quantity and base price from variations
        if ($this->has_variations && count($this->variations) > 0) {
            $validated['quantity'] = (int) collect($this->variations)->sum('quantity');
            $firstVar = collect($this->variations)->first();
            $validated['price'] = !empty($validated['price']) ? (float) $validated['price'] : (float) ($firstVar['price'] ?? 0);
            $validated['purchase_price'] = !empty($validated['purchase_price']) ? (float) $validated['purchase_price'] : (float) ($firstVar['purchase_price'] ?? 0);
        } else {
            $validated['price'] = (float) ($validated['price'] ?? 0);
            $validated['purchase_price'] = (float) ($validated['purchase_price'] ?? 0);
            $validated['quantity'] = (int) ($validated['quantity'] ?? 0);
        }

        // Create the product
        $validated['attributes_and_values'] = $attributeArray;
        // Normalize lookup values before insertion. This prevents stale browser
        // selections from violating SQLite foreign-key constraints.
        $validated['category_id'] = !empty($validated['category_id']) && Category::whereKey($validated['category_id'])->exists()
            ? (int) $validated['category_id'] : null;
        $validated['brand_id'] = !empty($validated['brand_id']) && Brand::whereKey($validated['brand_id'])->exists()
            ? (int) $validated['brand_id'] : null;
        $validated['warranty_id'] = !empty($validated['warranty_id']) && Warranty::whereKey($validated['warranty_id'])->exists()
            ? (int) $validated['warranty_id'] : null;
        $validated['created_by'] = auth()->user()?->exists ? auth()->id() : null;
        $validated['is_vatable'] = filter_var($validated['is_vatable'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $validated['has_variations'] = (bool) $this->has_variations;
        $validated['low_stock_threshold'] = !is_null($this->low_stock_threshold) && $this->low_stock_threshold !== '' ? (int) $this->low_stock_threshold : null;

        if ($this->has_variations && !$this->variations) {
            throw ValidationException::withMessages(['variations' => __('Add at least one variation.')]);
        }

        DB::transaction(function () use ($validated, $attributeArray) {
            $register = PurchaseService::registerForPayment(Money::cents($validated['paid_amount'] ?? 0));
            $product = Product::create($validated);
            $purchaseLines = [];

            // Save variations if enabled
            if ($this->has_variations && count($this->variations) > 0) {
                foreach ($this->variations as $var) {
                    $variation = $product->variations()->create([
                        'variation_name' => trim($var['variation_name']),
                        'supplier_id' => !empty($var['supplier_id']) ? (int) $var['supplier_id'] : (!empty($validated['supplier_id']) ? (int) $validated['supplier_id'] : null),
                        'attributes_and_values' => $var['attributes_and_values'] ?? [],
                        'sku' => !empty($var['sku']) ? trim($var['sku']) : null,
                        'serial_no' => !empty($var['serial_no']) ? trim($var['serial_no']) : null,
                        'price' => (float) $var['price'],
                        'purchase_price' => (float) ($var['purchase_price'] ?? 0),
                        'quantity' => (int) $var['quantity'],
                        'low_stock_threshold' => !empty($var['low_stock_threshold']) ? (int) $var['low_stock_threshold'] : null,
                        'created_by' => auth()->id(),
                    ]);
                    $purchaseLines[] = [
                        'product_variation_id' => $variation->id,
                        'supplier_id' => $variation->supplier_id,
                        'description' => $variation->variation_name,
                        'quantity' => $variation->quantity,
                        'purchase_price' => $variation->purchase_price,
                    ];
                }
            } else {
                $purchaseLines[] = [
                    'supplier_id' => ($validated['supplier_id'] ?? null) ?: null,
                    'description' => $product->name,
                    'quantity' => $product->quantity,
                    'purchase_price' => $product->purchase_price,
                ];
            }

            PurchaseService::recordReceipt($product, $purchaseLines, [
                'purchase_date' => $validated['purchase_date'] ?? null,
                'sale_price' => $product->price,
                'attributes_and_values' => $attributeArray,
                'paid_amount' => $validated['paid_amount'] ?? 0,
                'payment_method_id' => ($validated['payment_method_id'] ?? null) ?: null,
                'payment_reference' => $validated['payment_reference'] ?? null,
            ], $register);

            AuditLogger::log(
                'created_product',
                __(':user created new product [:name] (SKU: :sku, Qty: :qty, VAT: :vat)', [
                    'user' => auth()->user()->name,
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'qty' => $product->quantity,
                    'vat' => $product->is_vatable ? 'Yes' : 'No'
                ]),
                $product,
                ['price' => $product->price, 'quantity' => $product->quantity, 'has_variations' => $this->has_variations]
            );

        }, 3);

        $this->reset();
        $this->productAttributes = [
            ['name' => '','values' => '']
        ];
        $this->variations = [];
        $this->is_vatable = 0;
        $this->purchase_date = date('Y-m-d');

        session()->flash('success', __('Product added successfully with inventory records.'));
    }
    
    public function addAttributeField() {
        $this->productAttributes[] = [
            'name' => '',
            'values' => '',
        ];
    }

    public function deleteAttributeField($index) {
        unset($this->productAttributes[$index]);
        $this->productAttributes = array_values($this->productAttributes);
    }

    public function render()
    {
        if (!auth()->user()->hasPermissionTo('stock:create')) {
            return view('includes.unauthorized');
        }

        return view('livewire.stocks.stock-add', [
            'categories' => Category::all(),
            'brands' => Brand::all(),
            'suppliers' => Supplier::all(),
            'paymentMethods' => PaymentMethod::where('is_active', true)->orderBy('sort_order')->get(),
            'warranties' => Warranty::all(),
        ]);
    }
}
