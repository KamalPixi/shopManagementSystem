<?php

namespace App\Livewire;

use Livewire\Component;
use Livewire\WithFileUploads;
use App\Models\Product;
use App\Models\ProductVariation;
use App\Models\Warranty;
use App\Models\Shop;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Customer;
use App\Models\Deposit;
use Livewire\Attributes\Locked;
use App\Models\CashRegisterSession;
use App\Models\PaymentMethod;
use App\Models\CustomItem;
use App\Models\Category;
use App\Services\SaleService;
use App\Services\AuditLogger;
use App\Services\CheckoutAmounts;
use App\Services\Money;
use App\Services\SaleInventory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

class Pos extends Component
{
    use WithFileUploads;

    public $identifier = '';
    public $pendingVariationProductId = null;
    public $selectedVariationId = null;

    public $products = [];
    public $sale_items = [];

    public $subtotal = 0;
    public $discount = 0;
    public $gst = 0;
    public $grand_total = 0;

    public $customer_name = '';
    public $customer_phone_no = '';

    // for suggestion & selection
    public $customers;
    public $customer_id;

    public $gst_percent = 0;

    // Payment methods & reference
    public $payment_method = 'cash'; // cash, card, bank_transfer, other
    public $payment_reference = '';
    public $payment_attachment;
    public $is_split_payment = false;
    public $split_payments = [];
    public $advanceReference = '';
    #[Locked]
    public $advanceId = null;
    #[Locked]
    public $advanceAmount = 0;

    // Custom Item Modal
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
    public $showCustomModal = false;
    public $errorMessage = '';

    // Sale success overlay — shown after every completed sale
    public $showSaleSuccess = false;
    public $lastSaleId = null;
    public $lastReceiptNo = null;
    public $lastSaleTotal = null;
    #[Locked]
    public string $checkoutToken;

    // Register Opening Modal for POS
    public $showOpenRegisterModal = false;
    public $pos_opening_balance = 0;
    public $suggested_opening_balance = 0;
    public $pos_opening_note = '';

    // Register Close Previous Day Modal for POS (Option B)
    public $showClosePreviousDayModal = false;
    public $overdueSession = null;
    public $overdueExpected = 0;
    public $pos_closing_balance = 0;
    public $pos_closing_note = '';
    public $overdueDifference = 0;

    public function updated($propertyName) {
        $this->errorMessage = '';

        if ($propertyName === 'pos_closing_balance') {
            $this->overdueDifference = round((float) $this->pos_closing_balance - (float) $this->overdueExpected, 2);
            return;
        }

        if ($propertyName == 'customer_name') {
            if (empty($this->customer_name)) {
                $this->customer_id = null;
                $this->removeAdvance();
                $this->customers = [];
                return;
            }
            $this->customers = Customer::where('name', 'like', '%'. $this->customer_name .'%')->get();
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

        // When warranty_id changes for a cart line item, auto-fill its warranty_description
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
                    if ($variation && $qty > $variation->quantity) {
                        $this->sale_items[$itemKey]['quantity'] = max(1, $variation->quantity);
                        $this->errorMessage = __('Cannot exceed available variation stock! Only :qty in stock.', ['qty' => $variation->quantity]);
                    }
                } elseif (!empty($this->sale_items[$itemKey]['product_id'])) {
                    $product = collect($this->products)->firstWhere('id', $this->sale_items[$itemKey]['product_id']);
                    if (!$product) {
                        $product = Product::find($this->sale_items[$itemKey]['product_id']);
                    }
                    if ($product && $qty > $product->quantity) {
                        $this->sale_items[$itemKey]['quantity'] = max(1, $product->quantity);
                        $this->errorMessage = __('Cannot exceed available stock! Only :qty in stock for [:name].', ['qty' => $product->quantity, 'name' => $product->name]);
                    }
                }
            }
        }

        $this->calculate();
    }

    public function mount() {
        $this->checkoutToken = (string) Str::uuid();
        $shop = Shop::first();
        if ($shop) {
            $this->gst_percent = $shop->gst_percent;
        }
        $this->initSplitPayments();
    }

    public function initSplitPayments()
    {
        $methods = PaymentMethod::where('is_active', true)->orderBy('sort_order')->get();
        $this->split_payments = [];
        foreach ($methods as $m) {
            $this->split_payments[$m->code] = [
                'name' => $m->name,
                'amount' => '',
                'reference' => '',
            ];
        }
    }

    public function toggleSplitPayment()
    {
        $this->is_split_payment = !$this->is_split_payment;
        if ($this->is_split_payment) {
            if (empty($this->split_payments)) {
                $this->initSplitPayments();
            }
            $total = $this->amountDueCents() / 100;
            $currentAllocated = $this->getSplitPaidTotal();
            if ($currentAllocated == 0 && $total > 0) {
                $method = isset($this->split_payments[$this->payment_method]) ? $this->payment_method : 'cash';
                if (isset($this->split_payments[$method])) {
                    $this->split_payments[$method]['amount'] = number_format($total, 2, '.', '');
                }
            }
        }
    }

    public function fillRemainder($methodCode)
    {
        $otherAllocations = collect($this->split_payments)->except($methodCode)
            ->sum(fn ($payment) => Money::cents($payment['amount'] ?? 0));
        if (isset($this->split_payments[$methodCode])) {
            $this->split_payments[$methodCode]['amount'] = Money::amount(max(0, $this->amountDueCents() - $otherAllocations));
        }
    }

    public function getSplitPaidTotal(): float
    {
        return collect($this->split_payments)->sum(fn ($payment) => Money::cents($payment['amount'] ?? 0)) / 100;
    }

    public function getSplitRemainingAmount(): float
    {
        return ($this->amountDueCents() - Money::cents($this->getSplitPaidTotal())) / 100;
    }

    private function amountDueCents(): int
    {
        return Money::cents($this->grand_total) - $this->advanceAmount;
    }

    public function applyAdvance(): void
    {
        $this->validate(['advanceReference' => 'required|string|max:50']);
        $deposit = $this->availableAdvance()->first();
        if (!$deposit || $deposit->receivedCents() <= 0 || $deposit->receivedCents() > Money::cents($deposit->total_amount)
            || Money::cents($this->grand_total) < Money::cents($deposit->total_amount)
            || ($deposit->status === 'completed' && $deposit->receivedCents() !== Money::cents($deposit->total_amount))) {
            $this->addError('advanceReference', __('Select an unused advance for this customer and include its full agreed amount in the sale.'));
            return;
        }
        $this->advanceId = $deposit->id;
        $this->advanceAmount = $deposit->receivedCents();
    }

    public function removeAdvance(): void
    {
        $this->reset(['advanceId', 'advanceAmount', 'advanceReference']);
    }

    private function availableAdvance()
    {
        return Deposit::where('reference_no', strtoupper(trim($this->advanceReference)))
            ->where('customer_id', $this->customer_id)
            ->whereNotNull('customer_id')
            ->whereIn('status', ['pending', 'completed'])
            ->whereNull('applied_sale_id')
            ->with('movements');
    }

    public function add($scannedIdentifier = null) {
        if (!empty($scannedIdentifier)) {
            $this->identifier = trim($scannedIdentifier);
        }

        $selectedVariation = $this->selectedVariationId ? ProductVariation::with('product')->find($this->selectedVariationId) : null;
        $product = $selectedVariation?->product ?: Product::findBySkuSerialOrModel($this->identifier);
        $this->selectedVariationId = null;

        if (empty($product)) {
            session()->flash('failed', __('No product found [:id]', ['id' => $this->identifier]));
            $this->reset(['identifier']);
            $this->dispatch('focus-barcode-input');
            return;
        }

        // Check if a specific variation was matched
        $matchedVariation = $selectedVariation ?: ($product->relationLoaded('matchedVariation') ? $product->matchedVariation : null);
        if ($product->has_variations && !$matchedVariation) {
            $this->pendingVariationProductId = $product->id;
            $this->identifier = '';
            $this->dispatch('focus-barcode-input');
            return;
        }

        $this->pendingVariationProductId = null;

        if ($matchedVariation) {
            if ($matchedVariation->quantity < 1) {
                session()->flash('failed', __('Variation [:name] is out of stock!', ['name' => $matchedVariation->variation_name]));
                $this->reset(['identifier']);
                $this->dispatch('focus-barcode-input');
                return;
            }

            $itemKey = 'var_' . $matchedVariation->id;

            if (isset($this->sale_items[$itemKey])) {
                $qtyLeft = $matchedVariation->quantity - (int) $this->sale_items[$itemKey]['quantity'];
                if ($qtyLeft < 1) {
                    $this->reset(['identifier']);
                    $this->dispatch('focus-barcode-input');
                    return session()->flash('failed', __('Variation quantity out of stock!'));
                }
                $this->sale_items[$itemKey]['quantity'] += 1;
            } else {
                $this->products[] = $product;
                $this->sale_items[$itemKey] = [
                    'key' => $itemKey,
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
                    'stock' => $matchedVariation->quantity,
                ];
            }
        } else {
            // Standalone product or master product
            if ($product->quantity < 1) {
                session()->flash('failed', __('Out of stock!'));
                $this->reset(['identifier']);
                $this->dispatch('focus-barcode-input');
                return;
            }

            $itemKey = 'prod_' . $product->id;

            // increment count if already in cart
            if (isset($this->sale_items[$itemKey])) {
                $qtyLeft = $product->quantity - (int) $this->sale_items[$itemKey]['quantity'];
                if ($qtyLeft < 1) {
                    $this->reset(['identifier']);
                    $this->dispatch('focus-barcode-input');
                    return session()->flash('failed', __('Quantity out of stock!'));
                }
                $this->sale_items[$itemKey]['quantity'] += 1;
            } else {
                $this->products[] = $product;
                $this->sale_items[$itemKey] = [
                    'key' => $itemKey,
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
                    'stock' => $product->quantity,
                ];
            }
        }

        $this->reset(['identifier']);
        $this->calculate();
        $this->dispatch('focus-barcode-input');
    }

    public function selectVariation($variationId)
    {
        $variation = ProductVariation::where('product_id', $this->pendingVariationProductId)->find($variationId);
        if (!$variation) {
            session()->flash('failed', __('Variation not found. Search the product again.'));
            return;
        }
        $this->selectedVariationId = $variation->id;
        $this->add();
    }

    public function cancelVariationSelection()
    {
        $this->pendingVariationProductId = null;
        $this->dispatch('focus-barcode-input');
    }

    public function openCustomModal() {
        $this->reset([
            'custom_item_name',
            'custom_category_id',
            'custom_price',
            'custom_purchase_price',
            'custom_quantity',
            'custom_warranty_id',
            'custom_warranty_description',
            'custom_is_vatable',
            'custom_show_warranty_on_receipt',
            'custom_item_suggestions',
            'show_custom_suggestions',
        ]);
        $this->custom_category_id = '';
        $this->custom_quantity = 1;
        $this->custom_purchase_price = '';
        $this->custom_is_vatable = 1;
        $this->custom_show_warranty_on_receipt = 1;
        $this->showCustomModal = true;
    }

    public function closeCustomModal() {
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

    public function setCustomSalePrice($amount) {
        $this->custom_price = $amount;
    }

    public function setCustomPurchasePrice($amount) {
        $this->custom_purchase_price = $amount;
    }

    public function addCustomItem() {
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

        // Record or update usage in custom_items for future instant autocomplete suggestions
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
            // Ignore if recording fails to not disrupt checkout
        }

        $itemKey = 'custom_' . uniqid();

        $this->sale_items[$itemKey] = [
            'key' => $itemKey,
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

    public function openRegisterModal()
    {
        $lastSession = CashRegisterSession::where('status', 'closed')->latest('closed_at')->first();
        $this->suggested_opening_balance = (float) ($lastSession?->closing_balance ?? $lastSession?->expected_closing_balance ?? 0);
        $this->pos_opening_balance = $this->suggested_opening_balance;
        $this->pos_opening_note = '';
        $this->showOpenRegisterModal = true;
    }

    public function closeRegisterModal()
    {
        $this->showOpenRegisterModal = false;
    }

    public function openClosePreviousDayModal()
    {
        $overdueSession = CashRegisterSession::previousDayUnclosedSession();
        if ($overdueSession) {
            $this->overdueSession = $overdueSession;
            $this->overdueExpected = $overdueSession->calculateExpectedCash();
            $this->pos_closing_balance = $overdueSession->calculateExpectedCash();
            $this->overdueDifference = 0;
            $this->pos_closing_note = '';
            $this->showClosePreviousDayModal = true;
        }
    }

    public function closeClosePreviousDayModal()
    {
        $this->showClosePreviousDayModal = false;
        $this->overdueSession = null;
        $this->overdueExpected = 0;
        $this->overdueDifference = 0;
    }

    public function submitClosePreviousDay()
    {
        if (!auth()->user()->hasPermissionTo('cash-register:update')) {
            session()->flash('failed', __('Access denied!'));
            return;
        }

        $this->validate([
            'pos_closing_balance' => 'required|numeric|min:0',
            'pos_closing_note' => 'nullable|string|max:1000',
        ]);

        $result = DB::transaction(function () {
            $register = CashRegisterSession::where('status', 'open')->latest('opened_at')->lockForUpdate()->first();
            if (!$register || !$register->opened_at->isBefore(today())) {
                return null;
            }
            $expected = $register->calculateExpectedCash();
            $actual = round((float) $this->pos_closing_balance, 2);
            $difference = round($actual - $expected, 2);
            $register->update([
                'closing_balance' => $actual,
                'expected_closing_balance' => $expected,
                'difference' => $difference,
                'closed_by' => auth()->id(),
                'closed_at' => now(),
                'note' => $this->pos_closing_note,
                'status' => 'closed',
            ]);
            return [$register, $expected, $actual, $difference];
        }, 3);

        if (!$result) {
            $this->showClosePreviousDayModal = false;
            return;
        }
        [$overdueSession, $expected, $actual, $diff] = $result;

        AuditLogger::log(
            'register_closed_delayed',
            __(':user closed previous day\'s register (opened :date). Expected: :exp, Actual: :act, Diff: :diff', [
                'user' => auth()->user()->name,
                'date' => $overdueSession->opened_at->format('d/m/Y'),
                'exp' => number_format($expected, 2),
                'act' => number_format($actual, 2),
                'diff' => number_format($diff, 2)
            ]),
            $overdueSession,
            [
                'expected' => $expected,
                'closing_balance' => $actual,
                'difference' => $diff,
                'note' => $this->pos_closing_note,
                'is_delayed_close' => true,
                'opened_at' => $overdueSession->opened_at->toDateTimeString(),
            ]
        );

        $this->showClosePreviousDayModal = false;
        // Prompt for today's opening balance immediately
        $this->openRegisterModal();
        session()->flash('success', __('Previous day\'s drawer closed successfully. Please now enter today\'s opening balance.'));
    }

    public function submitOpeningBalance()
    {
        if (!auth()->user()->hasPermissionTo('cash-register:create')) {
            session()->flash('failed', __('Access denied!'));
            return;
        }

        // First verify no past day session remains unclosed
        $overdueSession = CashRegisterSession::previousDayUnclosedSession();
        if ($overdueSession) {
            $this->showOpenRegisterModal = false;
            $this->openClosePreviousDayModal();
            session()->flash('failed', __('Unclosed register from :date detected! Please close yesterday\'s drawer first.', ['date' => $overdueSession->opened_at->format('d/m/Y')]));
            return;
        }

        $this->validate([
            'pos_opening_balance' => 'required|numeric|min:0',
            'pos_opening_note' => 'nullable|string|max:1000',
        ]);

        $activeSession = CashRegisterSession::currentOpenSession();
        if ($activeSession && $activeSession->opened_at->isToday()) {
            $this->showOpenRegisterModal = false;
            session()->flash('success', __('Cash register is already open for today.'));
            return;
        }

        $session = CashRegisterSession::create([
            'user_id' => auth()->id(),
            'opening_balance' => $this->pos_opening_balance,
            'opened_at' => now(),
            'status' => 'open',
            'note' => $this->pos_opening_note,
        ]);

        AuditLogger::log(
            'register_opened',
            __(':user opened daily cash register with opening balance of :amount', [
                'user' => auth()->user()->name,
                'amount' => number_format($this->pos_opening_balance, 2)
            ]),
            $session,
            ['opening_balance' => $this->pos_opening_balance]
        );

        $this->showOpenRegisterModal = false;
        session()->flash('success', __('Cash register session opened successfully. You can now complete sales.'));
    }

    public function sale() {
        if (!auth()->user()->hasPermissionTo('sales:create')) {
            session()->flash('failed', __('Access denied!'));
            return;
        }

        $posted = Sale::where('checkout_token', $this->checkoutToken)->first();
        if ($posted) {
            $this->showCompletedSale($posted);
            return;
        }

        // Option B Strict Date Cutoff:
        // 1. Check if an unclosed session from yesterday/past days exists -> MUST close it first!
        $overdueSession = CashRegisterSession::previousDayUnclosedSession();
        if ($overdueSession) {
            $this->openClosePreviousDayModal();
            $msg = __('Unclosed register from :date detected! You must count and close yesterday\'s drawer before opening today\'s register or completing sales.', ['date' => $overdueSession->opened_at->format('d M Y')]);
            $this->errorMessage = $msg;
            session()->flash('failed', $msg);
            return;
        }

        // 2. Check if today's register is opened -> MUST enter today's opening balance!
        $todaySession = CashRegisterSession::todayOpenSession();
        if (!$todaySession) {
            $this->openRegisterModal();
            $msg = __('Cannot proceed with selling! Today\'s opening balance has not been entered yet. Please enter today\'s opening balance first.');
            $this->errorMessage = $msg;
            session()->flash('failed', $msg);
            return;
        }

        if (empty($this->customer_id)) {
            $this->validate([
                'customer_name' => 'nullable|string|max:255',
                'customer_phone_no' => 'nullable|string|max:255',
            ]);
        }

        if (empty($this->sale_items)) {
            session()->flash('failed', __('No items in cart to sell!'));
            return;
        }

        // Validate sale items
        $this->validate([
            'payment_attachment' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:3072',
            'sale_items' => 'required|array',
            'sale_items.*' => 'required|array',
            'sale_items.*.product_id' => 'nullable|exists:products,id',
            'sale_items.*.product_variation_id' => 'nullable|exists:product_variations,id',
            'sale_items.*.item_name' => 'required|string|max:255',
            'sale_items.*.warranty_id' => 'nullable|exists:warranties,id',
            'sale_items.*.attributes_and_values' => 'nullable|array',
            'sale_items.*.quantity' => CheckoutAmounts::QUANTITY_RULE,
            'sale_items.*.discount' => CheckoutAmounts::MONEY_RULE,
            'sale_items.*.price' => CheckoutAmounts::MONEY_RULE,
            'sale_items.*.purchase_price' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
            'sale_items.*.category_id' => 'nullable|exists:categories,id',
            'customer_id' => 'nullable|exists:customers,id',
        ]);

        $shop = Shop::first();
        $taxRate = (float) ($shop?->gst_percent ?? 0);
        $items = $this->sale_items;
        foreach ($items as &$item) {
            unset($item['original_vat'], $item['original_total'], $item['original_taxable']);
        }
        unset($item);
        $totals = CheckoutAmounts::calculate($items, $taxRate);
        CheckoutAmounts::validateTotals($totals);
        $amountDue = Money::cents($totals['grand_total']) - $this->advanceAmount;
        if ($amountDue < 0) {
            $this->addError('advanceReference', __('The advance exceeds the sale total.'));
            return;
        }
        if (!$this->is_split_payment && !($this->advanceId && $amountDue === 0)) {
            $this->validate([
                'payment_method' => ['required', Rule::exists('payment_methods', 'code')->where('is_active', true)],
                'payment_reference' => $this->payment_method === 'other' ? 'required|string|max:255' : 'nullable|string|max:255',
            ]);
        }

        if ($this->is_split_payment) {
            try {
                $payments = CheckoutAmounts::payments($this->split_payments, $amountDue);
            } catch (ValidationException $exception) {
                $this->addError('split_payments', $exception->validator->errors()->first());
                return;
            }
        } elseif ($amountDue > 0 || !$this->advanceId) {
            $payments = [[
                'payment_method' => $this->payment_method,
                'amount' => Money::amount($amountDue),
                'reference' => trim($this->payment_reference ?? '') ?: null,
            ]];
        } else {
            $payments = [];
        }

        $attachmentPath = $this->payment_attachment?->storeAs(
            'uploads/payments',
            Str::random(40) . '.' . $this->payment_attachment->getClientOriginalExtension(),
            'public_direct'
        );
        try {
            $sale = DB::transaction(function () use ($todaySession, $shop, $taxRate, $totals, $payments, $attachmentPath) {
                $register = CashRegisterSession::whereKey($todaySession->id)->lockForUpdate()->first();
                $posted = Sale::where('checkout_token', $this->checkoutToken)->first();
                if ($posted) {
                    return $posted;
                }
                if (!$register || $register->status !== 'open' || !$register->opened_at->isToday()) {
                    throw ValidationException::withMessages(['sale_items' => __('Open today’s cash register before completing the sale.')]);
                }

                $deposit = null;
                if ($this->advanceId) {
                    $deposit = $this->availableAdvance()->whereKey($this->advanceId)->lockForUpdate()->first();
                    if (!$deposit || $deposit->receivedCents() !== $this->advanceAmount
                        || Money::cents($totals['grand_total']) < Money::cents($deposit->total_amount)
                        || ($deposit->status === 'completed' && $deposit->receivedCents() !== Money::cents($deposit->total_amount))) {
                        throw ValidationException::withMessages(['advanceReference' => __('The advance changed. Remove it and apply it again.')]);
                    }
                    $payments[] = ['payment_method' => 'advance', 'amount' => Money::amount($this->advanceAmount), 'reference' => $deposit->reference_no];
                }

                $primaryMethod = count($payments) > 1 ? 'split' : ($payments[0]['payment_method'] ?? $this->payment_method);
                $sale = Sale::create([
                    'checkout_token' => $this->checkoutToken,
                    'total_price' => $totals['grand_total'],
                    'gst' => $totals['gst'],
                    'tax_rate' => $taxRate,
                    'discount' => $totals['discount'],
                    'created_by' => auth()->id(),
                    'payment_method' => $primaryMethod,
                    'payment_reference' => count($payments) === 1 ? $payments[0]['reference'] : null,
                    'payment_attachment' => $attachmentPath,
                    'cash_register_session_id' => $register->id,
                ]);
                $sale->payments()->createMany($payments);
                $deposit?->update([
                    'applied_sale_id' => $sale->id,
                    'remaining_balance' => '0.00',
                    'status' => 'completed',
                    'updated_by' => auth()->id(),
                ]);

                $items = SaleInventory::adjust($totals['items']);
                $deductVat = (bool) ($shop?->settings['deduct_vat_from_profit'] ?? false);
                $profitTotal = 0;
                foreach ($items as $item) {
                    unset($item['historical_cost']);
                    $attributes = SaleItem::checkoutAttributes($item, $deductVat);
                    $sale->saleItems()->create($attributes);
                    $profitTotal += Money::cents($attributes['profit']);
                }

                $customerId = $this->customer_id ?: null;
                $name = trim($this->customer_name ?? '');
                $phone = trim($this->customer_phone_no ?? '');
                if (!$customerId && ($name !== '' || $phone !== '')) {
                    $customerId = Customer::create(['name' => $name ?: $phone, 'phone_no' => $phone ?: null])->id;
                }
                $sale->update(['profit' => Money::amount($profitTotal), 'customer_id' => $customerId]);

                AuditLogger::log(
                    'pos_sale',
                    __(':user completed sale :receipt for :total via :payment (Items: :items)', [
                        'user' => auth()->user()->name,
                        'receipt' => $sale->receipt_no,
                        'total' => $sale->total_price,
                        'payment' => $sale->payment_method,
                        'items' => count($items),
                    ]),
                    $sale,
                    ['receipt_no' => $sale->receipt_no, 'total_price' => $sale->total_price, 'payments' => $payments]
                );
                return $sale;
            }, 3);
        } catch (\Throwable $exception) {
            if ($attachmentPath) {
                Storage::disk('public_direct')->delete($attachmentPath);
            }
            if ($exception instanceof ValidationException) {
                $this->errorMessage = $exception->validator->errors()->first();
                session()->flash('failed', $this->errorMessage);
                return;
            }
            throw $exception;
        }

        if (!$sale->wasRecentlyCreated && $attachmentPath) {
            Storage::disk('public_direct')->delete($attachmentPath);
        }

        if ($sale->wasRecentlyCreated) {
            try {
                $printerManager = app(\App\Services\PrinterManagerService::class);
                if (!empty($printerManager->getSettings()['pos']['auto_print_on_sale'])) {
                    $printerManager->printPosReceipt($sale);
                }
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        $this->showCompletedSale($sale);
    }

    private function showCompletedSale(Sale $sale): void
    {
        $this->clearPos();
        $this->resetValidation();
        $this->lastSaleId = $sale->id;
        $this->lastReceiptNo = $sale->receipt_no;
        $this->lastSaleTotal = number_format($sale->total_price, 2);
        $this->showSaleSuccess = true;
    }

    protected function calculate() {
        $totals = CheckoutAmounts::calculate($this->sale_items, (float) $this->gst_percent);
        $this->sale_items = $totals['items'];
        $this->subtotal = $totals['subtotal'];
        $this->discount = $totals['discount'];
        $this->gst = $totals['gst'];
        $this->grand_total = $totals['grand_total'];
    }

    public function dismissSaleSuccess()
    {
        $this->showSaleSuccess = false;
        $this->lastSaleId      = null;
        $this->lastReceiptNo   = null;
        $this->lastSaleTotal   = null;
    }

    public function printSaleReceipt($sale_id) {
        $s = new SaleService();
        $url = $s->generateSaleReceipt($sale_id);
        $this->dispatch('print-pdf', ['url' => $url]);
    }

    public function printSaleReceiptPos($sale_id, string $locale = 'en') {
        abort_unless(in_array($locale, ['en', 'fr'], true), 422);
        $sale = Sale::findOrFail($sale_id);
        $printerManager = app(\App\Services\PrinterManagerService::class);
        $result = $printerManager->printPosReceipt($sale, $locale);
        session()->flash($result['success'] ? 'message' : 'failed', $result['message']);
    }

    public function printSaleReceiptA4($sale_id) {
        $s = new SaleService();
        $url = $s->generateSaleReceiptA4($sale_id);

        $printerManager = app(\App\Services\PrinterManagerService::class);
        $a4Settings = $printerManager->getSettings()['a4'];
        if (!empty($a4Settings['auto_print'])) {
            $sale = Sale::with(['saleItems.product', 'saleItems.productVariation', 'saleItems.warranty', 'customer', 'createdBy'])->findOrFail($sale_id);
            $result = $printerManager->printA4Document(public_path('sales/sale_receipt_a4.pdf'), null,
                view('prints.sale-receipt-a4', ['sale' => $sale, 'shop' => Shop::first()])->render());
            session()->flash($result['success'] ? 'message' : 'failed', $result['message']);
            if ($result['success']) {
                return;
            }
        }

        $this->dispatch('print-pdf', ['url' => $url]);
    }

    public function delete($key) {
        unset($this->sale_items[$key]);
        $this->calculate();
    }

    public function incrementQuantity($key)
    {
        if (isset($this->sale_items[$key])) {
            $item = $this->sale_items[$key];
            // Check stock if linked to product/variant
            if (!empty($item['product_variation_id'])) {
                $variation = ProductVariation::find($item['product_variation_id']);
                if ($variation && $item['quantity'] >= $variation->quantity) {
                    session()->flash('failed', __('Maximum stock reached for :name (:stock left)', ['name' => $item['item_name'], 'stock' => $variation->quantity]));
                    return;
                }
            } elseif (!empty($item['product_id'])) {
                $product = Product::find($item['product_id']);
                if ($product && $item['quantity'] >= $product->quantity) {
                    session()->flash('failed', __('Maximum stock reached for :name (:stock left)', ['name' => $item['item_name'], 'stock' => $product->quantity]));
                    return;
                }
            }

            $this->sale_items[$key]['quantity'] += 1;
            $this->calculate();
        }
    }

    public function decrementQuantity($key)
    {
        if (isset($this->sale_items[$key])) {
            if ($this->sale_items[$key]['quantity'] > 1) {
                $this->sale_items[$key]['quantity'] -= 1;
                $this->calculate();
            } else {
                $this->delete($key);
            }
        }
    }

    public function setCustomer($customer_id) {
        if ($this->customer_id != $customer_id) {
            $this->removeAdvance();
        }
        $this->customer_id = $customer_id;
        $customer = Customer::find($customer_id);
        $this->customer_name = $customer?->name;
        $this->customer_phone_no = $customer?->phone_no;
        $this->customers = [];
    }

    public function clearPos() {
        $this->reset([
            'identifier',
            'products',
            'sale_items',
            'subtotal',
            'discount',
            'gst',
            'grand_total',
            'customer_id',
            'customers',
            'customer_name',
            'customer_phone_no',
            'custom_item_name',
            'custom_price',
            'custom_purchase_price',
            'custom_quantity',
            'custom_warranty_id',
            'payment_method',
            'payment_reference',
            'payment_attachment',
            'showCustomModal',
        ]);
        $this->payment_method = 'cash';
        $this->is_split_payment = false;
        $this->initSplitPayments();
        $this->removeAdvance();
        $this->checkoutToken = (string) Str::uuid();
    }

    public function render()
    {
        if (!auth()->user()->hasPermissionTo('pos:read')) {
            return view('includes.unauthorized');
        }

        $currentSession = CashRegisterSession::currentOpenSession();
        $todaySession = CashRegisterSession::todayOpenSession();
        $overdueSession = CashRegisterSession::previousDayUnclosedSession();

        return view('livewire.pos', [
            'warranties' => Warranty::all(),
            'categories' => Category::orderBy('name')->get(),
            'shop' => Shop::first(),
            'currentSession' => $currentSession,
            'todaySession' => $todaySession,
            'overdueSession' => $overdueSession,
            'paymentMethods' => PaymentMethod::where('is_active', true)->orderBy('sort_order')->get(),
        ]);
    }
}
