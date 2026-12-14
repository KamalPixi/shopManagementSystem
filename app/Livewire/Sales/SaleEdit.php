<?php

namespace App\Livewire\Sales;

use Livewire\Component;
use Livewire\WithFileUploads;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Product;
use App\Models\ProductVariation;
use App\Models\Warranty;
use App\Models\Shop;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\CustomItem;
use App\Models\Category;
use App\Services\AuditLogger;
use App\Services\CheckoutAmounts;
use App\Services\Money;
use App\Services\SaleInventory;
use App\Services\SaleReceiptAmounts;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SaleEdit extends Component
{
    use WithFileUploads;

    #[Locked]
    public $sale_id;
    #[Locked]
    public int $saleVersion = 0;
    public $sale;

    public $identifier = '';
    public $products = [];
    public $sale_items = [];

    // Track original quantities for stock adjustment: [product_id => total_original_qty]
    public $original_stock_quantities = [];
    public $original_variation_quantities = [];

    public $subtotal = 0;
    public $discount = 0;
    public $gst = 0;
    public $grand_total = 0;
    public $estimated_profit = 0;

    public $customer_name = '';
    public $customer_phone_no = '';
    public $customers = [];
    public $customer_id;

    public $gst_percent = 0;
    public $errorMessage = '';

    // Payment fields
    public $payment_method = 'cash';
    public $payment_reference = '';
    public $payment_attachment;
    public $existing_attachment;
    public $is_split_payment = false;
    public $split_payments = [];
    #[Locked]
    public $tax_exclusive = false;

    // For adding custom item
    public $showCustomModal = false;
    public $custom_item_name = '';
    public $custom_category_id = '';
    public $custom_price = '';
    public $custom_purchase_price = '';
    public $custom_quantity = 1;
    public $custom_warranty_id = '';
    public $custom_warranty_description = '';
    public $custom_is_vatable = 1;
    public $custom_show_warranty_on_receipt = 1;
    public $custom_item_suggestions = [];
    public $show_custom_suggestions = false;

    public function mount($sale_id)
    {
        $this->sale_id = $sale_id;
        $this->sale = Sale::with(['saleItems.product', 'saleItems.productVariation', 'customer', 'payments'])->findOrFail($sale_id);
        $this->saleVersion = (int) $this->sale->edit_version;

        $this->gst_percent = $this->sale->recordedTaxRate();
        $this->tax_exclusive = $this->sale->usesTaxExclusivePrices();

        $this->customer_id = $this->sale->customer_id;
        $this->customer_name = $this->sale->customer?->name ?? 'Walk In';
        $this->customer_phone_no = $this->sale->customer?->phone_no ?? '';

        $this->payment_method = $this->sale->payment_method ?: 'cash';
        $this->payment_reference = $this->sale->payment_reference ?: '';
        $this->existing_attachment = $this->sale->payment_attachment;
        $this->is_split_payment = $this->sale->isSplitPayment();
        $this->split_payments = $this->sale->payments->keyBy('payment_method')->map(fn ($payment) => [
            'amount' => $payment->amount,
            'reference' => $payment->reference,
        ])->all();
        $receiptAmounts = SaleReceiptAmounts::forSale($this->sale);

        $this->original_stock_quantities = [];
        $this->original_variation_quantities = [];

        foreach ($this->sale->saleItems->values() as $index => $item) {
            $itemKey = !empty($item->product_id) ? 'prod_' . $item->product_id . ($item->product_variation_id ? '_' . $item->product_variation_id : '') : 'custom_' . $item->id;

            if ($item->product) {
                $this->products[] = $item->product;
                $this->original_stock_quantities[$item->product_id] = ($this->original_stock_quantities[$item->product_id] ?? 0) + (int) $item->quantity;
                if ($item->product_variation_id) {
                    $this->original_variation_quantities[$item->product_variation_id] = ($this->original_variation_quantities[$item->product_variation_id] ?? 0) + (int) $item->quantity;
                }
            }

            $this->sale_items[$itemKey] = [
                'key' => $itemKey,
                'sale_item_id' => $item->id,
                'product_id' => $item->product_id,
                'product_variation_id' => $item->product_variation_id,
                'category_id' => $item->category_id ?: ($item->product?->category_id ?? null),
                'variation_name' => $item->productVariation?->variation_name,
                'item_name' => $item->name,
                'serial_no' => $item->productVariation?->serial_no ?: $item->product?->serial_no,
                'sku' => $item->productVariation?->sku ?: $item->product?->sku,
                'warranty_id' => $item->warranty_id,
                'warranty_description' => $item->warranty_description ?? ($item->warranty?->description ?? ''),
                'price' => (float) $item->price,
                'purchase_price' => (float) $item->purchase_price,
                'discount' => (float) $item->discount,
                'quantity' => (int) $item->quantity,
                'attributes_and_values' => $item->attributes_and_values ?? [],
                'total' => (float) $item->total,
                'original_total' => Money::cents($item->total),
                'original_vat' => Money::cents($receiptAmounts[$index]['vat']),
                'original_taxable' => (bool) $item->is_vatable,
                'is_vatable' => (bool) $item->is_vatable,
                'show_warranty_on_receipt' => (bool) $item->show_warranty_on_receipt,
                'show_serial_on_receipt' => (bool) $item->show_serial_on_receipt,
                'is_custom' => empty($item->product_id),
            ];
        }

        $this->calculate();
    }

    public function updated($propertyName)
    {
        $this->errorMessage = '';

        if ($propertyName == 'customer_name') {
            if (empty($this->customer_name)) {
                $this->customer_id = null;
                $this->customers = [];
                return;
            }
            $this->customers = Customer::where('name', 'like', '%' . $this->customer_name . '%')->get();
            return;
        }

        // When custom modal warranty changes, auto-fill description
        if ($propertyName == 'custom_warranty_id') {
            if (!empty($this->custom_warranty_id)) {
                $w = Warranty::find($this->custom_warranty_id);
                $this->custom_warranty_description = $w?->description ?? '';
            } else {
                $this->custom_warranty_description = '';
            }
            return;
        }

        // When warranty_id changes for a cart line item, auto-fill warranty_description
        if (preg_match('/^sale_items\.(.+)\.warranty_id$/', $propertyName, $matches)) {
            $itemKey = $matches[1];
            if (isset($this->sale_items[$itemKey])) {
                $wid = $this->sale_items[$itemKey]['warranty_id'];
                if (!empty($wid)) {
                    $warranty = Warranty::find($wid);
                    $this->sale_items[$itemKey]['warranty_description'] = $warranty?->description ?? '';
                    $this->sale_items[$itemKey]['show_warranty_on_receipt'] = true;
                } else {
                    $this->sale_items[$itemKey]['warranty_description'] = '';
                }
            }
            return;
        }

        // Validate stock if item quantity changed
        if (preg_match('/^sale_items\.(.+)\.quantity$/', $propertyName, $matches)) {
            $itemKey = $matches[1];
            if (isset($this->sale_items[$itemKey])) {
                $qty = (int) $this->sale_items[$itemKey]['quantity'];
                if ($qty < 1) {
                    $this->sale_items[$itemKey]['quantity'] = 1;
                    $this->errorMessage = __('Quantity must be at least 1.');
                } elseif (!empty($this->sale_items[$itemKey]['product_variation_id'])) {
                    $variation = ProductVariation::find($this->sale_items[$itemKey]['product_variation_id']);
                    $originalQty = $this->original_variation_quantities[$variation?->id] ?? 0;
                    $availableTotal = ($variation ? $variation->quantity : 0) + $originalQty;
                    if ($qty > $availableTotal) {
                        $this->sale_items[$itemKey]['quantity'] = max(1, $availableTotal);
                        $this->errorMessage = __('Cannot exceed available variation stock (:avail in stock + :orig original)!', ['avail' => $variation ? $variation->quantity : 0, 'orig' => $originalQty]);
                    }
                } elseif (!empty($this->sale_items[$itemKey]['product_id'])) {
                    $pid = $this->sale_items[$itemKey]['product_id'];
                    $product = collect($this->products)->firstWhere('id', $pid) ?: Product::find($pid);
                    $originalQty = $this->original_stock_quantities[$pid] ?? 0;
                    $availableTotal = ($product ? $product->quantity : 0) + $originalQty;

                    if ($qty > $availableTotal) {
                        $this->sale_items[$itemKey]['quantity'] = max(1, $availableTotal);
                        $this->errorMessage = __('Cannot exceed available stock (:avail in stock + :orig original)!', [
                            'avail' => $product ? $product->quantity : 0,
                            'orig' => $originalQty,
                        ]);
                    }
                }
            }
        }

        $this->calculate();
    }

    public function add()
    {
        $product = Product::findBySkuSerialOrModel($this->identifier);

        if (empty($product)) {
            session()->flash('failed', __('No product found [:id]', ['id' => $this->identifier]));
            $this->dispatch('focus-barcode-input');
            return;
        }

        $matchedVariation = $product->relationLoaded('matchedVariation') ? $product->matchedVariation : null;
        if ($product->has_variations && !$matchedVariation) {
            session()->flash('failed', __('Scan or enter a variation SKU or serial number to select its price and stock.'));
            return;
        }

        if ($matchedVariation) {
            $itemKey = 'var_' . $matchedVariation->id;
            if (isset($this->sale_items[$itemKey])) {
                $this->sale_items[$itemKey]['quantity'] += 1;
            } else {
                $this->products[] = $product;
                $this->sale_items[$itemKey] = [
                    'key' => $itemKey,
                    'sale_item_id' => null,
                    'product_id' => $product->id,
                    'product_variation_id' => $matchedVariation->id,
                    'category_id' => $product->category_id,
                    'variation_name' => $matchedVariation->variation_name,
                    'item_name' => $product->name . ' (' . $matchedVariation->variation_name . ')',
                    'serial_no' => $matchedVariation->serial_no ?: $product->serial_no,
                    'sku' => $matchedVariation->sku ?: $product->sku,
                    'warranty_id' => $product->warranty?->id,
                    'warranty_description' => $product->warranty?->description ?? '',
                    'price' => (float) $matchedVariation->price,
                    'purchase_price' => (float) $matchedVariation->purchase_price,
                    'discount' => 0,
                    'quantity' => 1,
                    'attributes_and_values' => $matchedVariation->attributes_and_values ?? ($product->attributes_and_values ?? []),
                    'total' => 0.00,
                    'is_vatable' => (bool) $product->is_vatable,
                    'show_warranty_on_receipt' => true,
                    'show_serial_on_receipt' => !empty($matchedVariation->serial_no ?: $product->serial_no),
                    'is_custom' => false,
                ];
            }
        } else {
            $itemKey = 'prod_' . $product->id;
            if (isset($this->sale_items[$itemKey])) {
                $this->sale_items[$itemKey]['quantity'] += 1;
            } else {
                $this->products[] = $product;
                $this->sale_items[$itemKey] = [
                    'key' => $itemKey,
                    'sale_item_id' => null,
                    'product_id' => $product->id,
                    'product_variation_id' => null,
                    'category_id' => $product->category_id,
                    'variation_name' => null,
                    'item_name' => $product->name,
                    'serial_no' => $product->serial_no,
                    'sku' => $product->sku,
                    'warranty_id' => $product->warranty?->id,
                    'warranty_description' => $product->warranty?->description ?? '',
                    'price' => (float) $product->price,
                    'purchase_price' => (float) $product->purchase_price,
                    'discount' => 0,
                    'quantity' => 1,
                    'attributes_and_values' => [],
                    'total' => 0.00,
                    'is_vatable' => (bool) $product->is_vatable,
                    'show_warranty_on_receipt' => true,
                    'show_serial_on_receipt' => !empty($product->serial_no),
                    'is_custom' => false,
                ];
            }
        }

        $this->reset(['identifier']);
        $this->calculate();
        $this->dispatch('focus-barcode-input');
    }

    public function openCustomModal()
    {
        $this->reset([
            'custom_item_name',
            'custom_category_id',
            'custom_price',
            'custom_purchase_price',
            'custom_quantity',
            'custom_warranty_id',
            'custom_warranty_description',
        ]);
        $this->custom_category_id = '';
        $this->custom_quantity = 1;
        $this->custom_purchase_price = '';
        $this->custom_is_vatable = 1;
        $this->custom_show_warranty_on_receipt = 1;
        $this->custom_item_suggestions = [];
        $this->show_custom_suggestions = false;
        $this->showCustomModal = true;
    }

    public function closeCustomModal()
    {
        $this->showCustomModal = false;
        $this->show_custom_suggestions = false;
        $this->custom_item_suggestions = [];
        $this->dispatch('focus-barcode-input');
    }

    public function updatedCustomItemName($value)
    {
        $trimmed = trim((string) $value);
        if (mb_strlen($trimmed) >= 1) {
            $this->custom_item_suggestions = CustomItem::searchSuggestions($trimmed, 8)->toArray();
            $this->show_custom_suggestions = count($this->custom_item_suggestions) > 0;
        } else {
            $this->custom_item_suggestions = [];
            $this->show_custom_suggestions = false;
        }
    }

    public function selectCustomSuggestion($id)
    {
        $item = CustomItem::find($id);
        if ($item) {
            $this->custom_item_name = $item->name;
            if ($item->price > 0) {
                $this->custom_price = (float) $item->price;
            }
            if ($item->purchase_price > 0) {
                $this->custom_purchase_price = (float) $item->purchase_price;
            }
            if ($item->category_id) {
                $this->custom_category_id = $item->category_id;
            }
            if ($item->warranty_id) {
                $this->custom_warranty_id = $item->warranty_id;
            }
            if ($item->warranty_description) {
                $this->custom_warranty_description = $item->warranty_description;
            }
            $this->custom_is_vatable = $item->is_vatable ? 1 : 0;
        }
        $this->custom_item_suggestions = [];
        $this->show_custom_suggestions = false;
    }

    public function hideCustomSuggestions()
    {
        $this->show_custom_suggestions = false;
    }

    public function setCustomSalePrice($amount)
    {
        $this->custom_price = $amount;
    }

    public function setCustomPurchasePrice($amount)
    {
        $this->custom_purchase_price = $amount;
    }

    public function addCustomItem()
    {
        $this->validate([
            'custom_item_name' => 'required|string|max:255',
            'custom_category_id' => 'nullable|exists:categories,id',
            'custom_price' => 'required|numeric|min:0',
            'custom_purchase_price' => 'nullable|numeric|min:0',
            'custom_quantity' => 'required|integer|min:1',
            'custom_warranty_id' => 'nullable|exists:warranties,id',
            'custom_warranty_description' => 'nullable|string|max:1000',
        ]);

        $cleanName = trim($this->custom_item_name);

        try {
            CustomItem::recordUsage(
                $cleanName,
                (float) $this->custom_price,
                (float) ($this->custom_purchase_price ?: 0),
                !empty($this->custom_warranty_id) ? (int) $this->custom_warranty_id : null,
                !empty($this->custom_warranty_description) ? trim($this->custom_warranty_description) : null,
                (bool) $this->custom_is_vatable,
                !empty($this->custom_category_id) ? (int) $this->custom_category_id : null
            );
        } catch (\Throwable $e) {
            // Ignore if recording fails
        }

        $itemKey = 'custom_' . uniqid();

        $this->sale_items[$itemKey] = [
            'key' => $itemKey,
            'sale_item_id' => null,
            'product_id' => null,
            'product_variation_id' => null,
            'category_id' => !empty($this->custom_category_id) ? (int) $this->custom_category_id : null,
            'variation_name' => null,
            'item_name' => $cleanName,
            'serial_no' => null,
            'sku' => null,
            'warranty_id' => !empty($this->custom_warranty_id) ? $this->custom_warranty_id : null,
            'warranty_description' => trim($this->custom_warranty_description),
            'price' => (float) $this->custom_price,
            'purchase_price' => (float) ($this->custom_purchase_price ?: 0),
            'discount' => 0,
            'quantity' => (int) $this->custom_quantity,
            'attributes_and_values' => [],
            'total' => 0.00,
            'is_vatable' => (bool) $this->custom_is_vatable,
            'show_warranty_on_receipt' => (bool) $this->custom_show_warranty_on_receipt,
            'show_serial_on_receipt' => false,
            'is_custom' => true,
        ];

        $this->closeCustomModal();
        $this->calculate();
    }

    public function delete($key)
    {
        unset($this->sale_items[$key]);
        $this->calculate();
    }

    public function setCustomer($customer_id)
    {
        $this->customer_id = $customer_id;
        $customer = Customer::find($customer_id);
        $this->customer_name = $customer?->name;
        $this->customer_phone_no = $customer?->phone_no;
        $this->customers = [];
    }

    protected function calculate()
    {
        $totals = CheckoutAmounts::calculate($this->sale_items, (float) $this->gst_percent, $this->tax_exclusive);
        $this->sale_items = $totals['items'];
        $this->subtotal = $totals['subtotal'];
        $this->discount = $totals['discount'];
        $this->gst = $totals['gst'];
        $this->grand_total = $totals['grand_total'];

        $deductVat = (bool) (Shop::first()?->settings['deduct_vat_from_profit'] ?? false);
        $profit = collect($this->sale_items)->sum(fn ($item) => Money::cents($item['total'])
            - Money::cents($item['purchase_price'] ?? 0) * (int) $item['quantity']
            - ($deductVat ? Money::cents($item['vat_amount']) : 0));
        $this->estimated_profit = Money::amount($profit);
    }

    public function fillPaymentRemainder(string $method): void
    {
        $other = collect($this->split_payments)->except($method)->sum(fn ($payment) => Money::cents($payment['amount'] ?? 0));
        $this->split_payments[$method]['amount'] = Money::amount(max(0, Money::cents($this->grand_total) - $other));
    }

    public function updateSale()
    {
        abort_unless(auth()->user()->hasPermissionTo('sales:update'), 403);

        $this->validate([
            'customer_id' => 'nullable|exists:customers,id',
            'customer_name' => 'nullable|string|max:255',
            'customer_phone_no' => 'nullable|string|max:255',
            'payment_reference' => 'nullable|string|max:255',
            'payment_attachment' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:3072',
            'sale_items' => 'required|array',
            'sale_items.*.item_name' => 'required|string|max:255',
            'sale_items.*.quantity' => CheckoutAmounts::QUANTITY_RULE,
            'sale_items.*.price' => CheckoutAmounts::MONEY_RULE,
            'sale_items.*.purchase_price' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
            'sale_items.*.discount' => CheckoutAmounts::MONEY_RULE,
            'sale_items.*.product_id' => 'nullable|exists:products,id',
            'sale_items.*.product_variation_id' => 'nullable|exists:product_variations,id',
            'sale_items.*.category_id' => 'nullable|exists:categories,id',
            'sale_items.*.warranty_id' => 'nullable|exists:warranties,id',
        ]);

        $newAttachment = $this->payment_attachment?->storeAs(
            'uploads/payments',
            Str::random(40) . '.' . $this->payment_attachment->getClientOriginalExtension(),
            'public_direct'
        );

        try {
            DB::transaction(function () use ($newAttachment) {
                $sale = Sale::with(['saleItems', 'payments'])->lockForUpdate()->findOrFail($this->sale_id);
                $register = $sale->cashRegisterSession()->lockForUpdate()->first();
                if ($this->saleVersion !== (int) $sale->edit_version) {
                    throw ValidationException::withMessages(['sale_items' => __('The sale changed since this page opened. Reload before saving.')]);
                }
                if ($register?->status === 'closed' || $sale->advance()->exists()) {
                    throw ValidationException::withMessages(['sale_items' => __('This sale is locked because its register is closed or an advance was applied.')]);
                }

                $receiptAmounts = SaleReceiptAmounts::forSale($sale);
                $existingItems = $sale->saleItems->values();
                $itemsById = $existingItems->keyBy('id');
                $vatById = $existingItems->mapWithKeys(fn ($item, $index) => [$item->id => $receiptAmounts[$index]['vat']]);
                $taxRate = $sale->recordedTaxRate();
                $items = $this->sale_items;
                $usedItems = [];
                foreach ($items as &$item) {
                    unset($item['original_vat'], $item['original_total'], $item['original_taxable'], $item['historical_cost'], $item['existing_item_id']);
                    $existing = $itemsById->get($item['sale_item_id'] ?? null);
                    if ($existing && !isset($usedItems[$existing->id])
                        && (int) $existing->product_id === (int) ($item['product_id'] ?? 0)
                        && (int) $existing->product_variation_id === (int) ($item['product_variation_id'] ?? 0)) {
                        $usedItems[$existing->id] = true;
                        $item['existing_item_id'] = $existing->id;
                        $item['original_vat'] = Money::cents($vatById[$existing->id]);
                        $item['original_total'] = Money::cents($existing->total);
                        $item['original_taxable'] = (bool) $existing->is_vatable;
                        if ($existing->product_id) {
                            $item['historical_cost'] = $existing->purchase_price;
                        }
                    }
                }
                unset($item);
                $totals = CheckoutAmounts::calculate($items, $taxRate, $sale->usesTaxExclusivePrices());
                CheckoutAmounts::validateTotals($totals);

                $existingMethods = $sale->payments->pluck('payment_method')->push($sale->payment_method)->filter()->all();
                $amountDue = Money::cents($totals['grand_total']);
                if ($this->is_split_payment || $sale->isSplitPayment()) {
                    try {
                        $payments = CheckoutAmounts::payments($this->split_payments, $amountDue, $existingMethods);
                    } catch (ValidationException $exception) {
                        throw ValidationException::withMessages(['split_payments' => $exception->validator->errors()->first()]);
                    }
                } else {
                    $allowed = PaymentMethod::where('is_active', true)->pluck('code')->merge($existingMethods)->reject(fn ($method) => $method === 'split')->all();
                    $this->validate([
                        'payment_method' => ['required', Rule::in($allowed)],
                        'payment_reference' => $this->payment_method === 'other' ? 'required|string|max:255' : 'nullable|string|max:255',
                    ]);
                    $payments = [[
                        'payment_method' => $this->payment_method,
                        'amount' => Money::amount($amountDue),
                        'reference' => trim($this->payment_reference ?? '') ?: null,
                    ]];
                }

                $items = SaleInventory::adjust($totals['items'], $existingItems);
                $sale->saleItems()->whereNotIn('id', array_keys($usedItems))->delete();
                $deductVat = (bool) (Shop::first()?->settings['deduct_vat_from_profit'] ?? false);
                $profitTotal = 0;
                foreach ($items as $item) {
                    $attributes = SaleItem::checkoutAttributes($item, $deductVat);
                    $profitTotal += Money::cents($attributes['profit']);
                    if (isset($item['existing_item_id'])) {
                        $itemsById->get($item['existing_item_id'])->update($attributes);
                    } else {
                        $sale->saleItems()->create($attributes);
                    }
                }

                $customerId = $this->customer_id ?: null;
                $name = trim($this->customer_name ?? '');
                $phone = trim($this->customer_phone_no ?? '');
                if (!$customerId && ($name !== '' || $phone !== '') && ($name !== 'Walk In' || $phone !== '')) {
                    $customerId = Customer::create(['name' => $name ?: $phone, 'phone_no' => $phone ?: null])->id;
                }

                $sale->update([
                    'total_price' => $totals['grand_total'],
                    'gst' => $totals['gst'],
                    'tax_rate' => $taxRate,
                    'discount' => $totals['discount'],
                    'profit' => Money::amount($profitTotal),
                    'customer_id' => $customerId,
                    'payment_method' => count($payments) > 1 ? 'split' : ($payments[0]['payment_method'] ?? 'cash'),
                    'payment_reference' => count($payments) === 1 ? $payments[0]['reference'] : null,
                    'payment_attachment' => $newAttachment ?? $sale->payment_attachment,
                    'updated_by' => auth()->id(),
                    'edit_version' => $sale->edit_version + 1,
                ]);

                $oldPayments = $sale->payments->map->only(['payment_method', 'amount', 'reference'])->all();
                if ($oldPayments !== $payments) {
                    $sale->payments()->delete();
                    $sale->payments()->createMany($payments);
                }
                AuditLogger::log('updated_sale', __('Sale :receipt updated.', ['receipt' => $sale->receipt_no]), $sale, [
                    'previous_payments' => $oldPayments,
                    'payments' => $payments,
                ]);
            }, 3);
        } catch (\Throwable $exception) {
            if ($newAttachment) {
                Storage::disk('public_direct')->delete($newAttachment);
            }
            throw $exception;
        }

        session()->flash('success', __('Sale updated successfully.'));
        return redirect()->route('sales.show', $this->sale_id);
    }

    public function render()
    {
        return view('livewire.sales.sale-edit', [
            'warranties' => Warranty::all(),
            'categories' => Category::orderBy('name')->get(),
            'shop' => Shop::first(),
            'paymentMethods' => PaymentMethod::where('is_active', true)->orWhereIn('code', array_keys($this->split_payments))->orderBy('sort_order')->get(),
        ]);
    }
}
