<?php

namespace App\Livewire\Deposits;

use Livewire\Component;
use Livewire\WithPagination;
use App\Models\Deposit;
use App\Models\Customer;
use App\Models\CashRegisterSession;
use App\Models\MoneyMovement;
use Illuminate\Support\Str;
use App\Models\Shop;
use App\Models\PaymentMethod;
use App\Services\DepositService;
use App\Services\PrinterManagerService;
use App\Services\AuditLogger;
use App\Services\Money;
use App\Services\CheckoutAmounts;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class Deposits extends Component
{
    use WithPagination;

    // Search and Filters
    public $search = '';
    public $status_filter = '';
    public $date_from = '';
    public $date_to = '';

    // Modal state
    public $showModal = false;
    #[Locked]
    public $editId = null;
    #[Locked]
    public $collectionId = null;
    #[Locked]
    public string $advanceToken;
    #[Locked]
    public ?string $collectionToken = null;
    public $collectionAmount = '';
    public $collectionMethod = 'cash';
    public $collectionReference = '';

    // Success / Print language selection overlay
    public $showSuccessModal = false;
    public $lastDepositId = null;
    public $lastReferenceNo = null;
    public $lastCustomerName = null;
    public $lastDepositAmount = null;
    public $lastRemainingBalance = null;

    // Form inputs
    public $customer_id = null;
    public $customer_name = '';
    public $customer_phone = '';
    public $customer_email = '';
    public $item_description = '';
    public $total_amount = '';
    public $deposit_amount = '';
    public $remaining_balance = 0;
    public $payment_method = 'cash';
    public $payment_reference = '';
    public $notes = '';

    // Customer suggestions
    public $customer_suggestions = [];
    public $show_customer_suggestions = false;

    public function mount(): void
    {
        $this->advanceToken = (string) Str::uuid();
    }

    protected function rules(): array
    {
        return [
            'customer_name' => 'required|string|max:255',
            'customer_phone' => 'nullable|string|max:50',
            'customer_email' => 'nullable|email|max:100',
            'item_description' => 'required|string|max:1000',
            'customer_id' => 'nullable|exists:customers,id',
            'total_amount' => CheckoutAmounts::MONEY_RULE . '|gt:0',
            'deposit_amount' => CheckoutAmounts::MONEY_RULE . '|gt:0|lte:total_amount',
            'payment_method' => ['required', Rule::exists('payment_methods', 'code')->where('is_active', true)],
            'payment_reference' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:1000',
        ];
    }

    public function updated($propertyName)
    {
        if ($propertyName === 'customer_name') {
            $trimmed = trim($this->customer_name);
            if (strlen($trimmed) >= 2) {
                $this->customer_suggestions = Customer::where('name', 'like', "%{$trimmed}%")
                    ->orWhere('phone_no', 'like', "%{$trimmed}%")
                    ->take(5)
                    ->get()
                    ->toArray();
                $this->show_customer_suggestions = !empty($this->customer_suggestions);
            } else {
                $this->customer_suggestions = [];
                $this->show_customer_suggestions = false;
            }
        }

        if (in_array($propertyName, ['total_amount', 'deposit_amount'], true)) {
            $this->calculateBalance();
        }
    }

    public function calculateBalance(): void
    {
        if (!$this->editId) {
            $this->remaining_balance = Money::amount(Money::cents($this->total_amount) - Money::cents($this->deposit_amount));
        }
    }

    public function selectCustomer(int $id): void
    {
        $customer = Customer::find($id);
        if ($customer) {
            $this->customer_id = $customer->id;
            $this->customer_name = $customer->name;
            $this->customer_phone = $customer->phone_no;
            $this->customer_email = $customer->email;
        }
        $this->show_customer_suggestions = false;
    }

    public function openCreateModal(): void
    {
        $this->resetValidation();
        $this->advanceToken = (string) Str::uuid();
        $this->reset([
            'editId',
            'customer_id',
            'customer_name',
            'customer_phone',
            'customer_email',
            'item_description',
            'total_amount',
            'deposit_amount',
            'remaining_balance',
            'payment_method',
            'payment_reference',
            'notes',
            'customer_suggestions',
            'show_customer_suggestions',
        ]);

        $this->payment_method = 'cash';
        $this->showModal = true;
    }

    public function openEditModal(int $id): void
    {
        $this->resetValidation();
        $deposit = Deposit::findOrFail($id);

        $this->editId = $deposit->id;
        $this->customer_id = $deposit->customer_id;
        $this->customer_name = $deposit->customer_name;
        $this->customer_phone = $deposit->customer_phone;
        $this->customer_email = $deposit->customer_email;
        $this->item_description = $deposit->item_description;
        $this->total_amount = $deposit->total_amount;
        $this->deposit_amount = $deposit->deposit_amount;
        $this->remaining_balance = $deposit->remaining_balance;
        $this->payment_method = $deposit->payment_method;
        $this->payment_reference = $deposit->payment_reference;
        $this->notes = $deposit->notes;

        $this->showModal = true;
    }

    public function closeModal(): void
    {
        $this->showModal = false;
        $this->show_customer_suggestions = false;
    }

    public function saveDeposit(): void
    {
        $this->authorizeAction($this->editId ? 'update' : 'create');
        $rules = $this->rules();
        if ($this->editId) {
            $rules = collect($rules)->except(['total_amount', 'deposit_amount', 'payment_method', 'payment_reference'])->all();
        }
        $this->validate($rules);

        $deposit = DB::transaction(function () {
            $details = [
                'customer_name' => $this->customer_name,
                'customer_phone' => $this->customer_phone,
                'customer_email' => $this->customer_email,
                'item_description' => $this->item_description,
                'notes' => $this->notes,
            ];
            if ($this->editId) {
                $deposit = Deposit::lockForUpdate()->findOrFail($this->editId);
                $deposit->update($details + ['updated_by' => auth()->id()]);
                AuditLogger::log('deposit_updated', __('Deposit receipt #:ref updated successfully.', ['ref' => $deposit->reference_no]), $deposit);
                return $deposit;
            }

            $register = $this->lockRegister('deposit_amount');
            $posted = MoneyMovement::where('posting_token', $this->advanceToken)->first();
            if ($posted) {
                return Deposit::findOrFail($posted->deposit_id);
            }
            $customer = $this->customer_id ? Customer::findOrFail($this->customer_id) : Customer::firstOrCreate(
                ['name' => $this->customer_name, 'phone_no' => $this->customer_phone ?: null],
                ['email' => $this->customer_email ?: null]
            );
            $amount = Money::cents($this->deposit_amount);
            $balance = Money::cents($this->total_amount) - $amount;
            $deposit = Deposit::create($details + [
                'customer_id' => $customer->id,
                'reference_no' => Deposit::generateNextReferenceNo(),
                'total_amount' => Money::amount(Money::cents($this->total_amount)),
                'deposit_amount' => Money::amount($amount),
                'remaining_balance' => Money::amount($balance),
                'payment_method' => $this->payment_method,
                'payment_reference' => $this->payment_reference ?: null,
                'status' => $balance === 0 ? 'completed' : 'pending',
                'created_by' => auth()->id(),
            ]);
            $this->recordPayment($register, $deposit, 'advance', $amount, $this->payment_method, $this->payment_reference, $this->advanceToken);
            AuditLogger::log('deposit_created', __('Deposit receipt #:ref created successfully.', ['ref' => $deposit->reference_no]), $deposit);
            return $deposit;
        }, 3);

        if ($this->editId) {
            session()->flash('message', __('Deposit receipt #:ref updated successfully.', ['ref' => $deposit->reference_no]));
        } else {
            session()->flash('message', __('Deposit receipt #:ref created successfully.', ['ref' => $deposit->reference_no]));
            $this->lastDepositId = $deposit->id;
            $this->lastReferenceNo = $deposit->reference_no;
            $this->lastCustomerName = $deposit->customer_name;
            $this->lastDepositAmount = number_format((float) $deposit->deposit_amount, 2);
            $this->lastRemainingBalance = number_format((float) $deposit->remaining_balance, 2);
            $this->showSuccessModal = true;
        }
        $this->closeModal();
    }

    public function dismissDepositSuccess(): void
    {
        $this->showSuccessModal = false;
        $this->lastDepositId = null;
        $this->lastReferenceNo = null;
        $this->lastCustomerName = null;
        $this->lastDepositAmount = null;
        $this->lastRemainingBalance = null;
    }

    public function openCollection(int $id): void
    {
        $this->authorizeAction('update');
        $deposit = Deposit::findOrFail($id);
        if ($deposit->status !== 'pending' || $deposit->applied_sale_id) {
            return;
        }

        $this->resetValidation();
        $this->collectionId = $id;
        $this->collectionToken = (string) Str::uuid();
        $this->collectionAmount = $deposit->remaining_balance;
        $this->collectionMethod = 'cash';
        $this->collectionReference = '';
    }

    public function closeCollection(): void
    {
        $this->reset(['collectionId', 'collectionAmount', 'collectionMethod', 'collectionReference', 'collectionToken']);
    }

    public function collectPayment(): void
    {
        $this->authorizeAction('update');
        $this->validate([
            'collectionId' => 'required|integer',
            'collectionAmount' => CheckoutAmounts::MONEY_RULE . '|gt:0',
            'collectionMethod' => ['required', Rule::exists('payment_methods', 'code')->where('is_active', true)],
            'collectionReference' => 'nullable|string|max:255',
        ]);

        DB::transaction(function () {
            $register = $this->lockRegister('collectionAmount');
            if (MoneyMovement::where('posting_token', $this->collectionToken)->exists()) {
                return;
            }
            $deposit = Deposit::lockForUpdate()->findOrFail($this->collectionId);
            $amount = Money::cents($this->collectionAmount);
            $balance = Money::cents($deposit->remaining_balance);
            if ($deposit->status !== 'pending' || $deposit->applied_sale_id || $amount > $balance) {
                throw ValidationException::withMessages(['collectionAmount' => __('The payment exceeds the remaining balance or this advance is already settled.')]);
            }

            $this->recordPayment($register, $deposit, 'installment', $amount, $this->collectionMethod, $this->collectionReference, $this->collectionToken);
            $remaining = $balance - $amount;
            $deposit->update([
                'remaining_balance' => Money::amount($remaining),
                'status' => $remaining === 0 ? 'completed' : 'pending',
                'updated_by' => auth()->id(),
            ]);
            AuditLogger::log('deposit_payment', __('Payment recorded for deposit :ref.', ['ref' => $deposit->reference_no]), $deposit, [
                'amount' => Money::amount($amount),
                'method' => $this->collectionMethod,
                'remaining_balance' => $deposit->remaining_balance,
            ]);
        }, 3);

        $this->closeCollection();
        session()->flash('message', __('Payment recorded.'));
    }

    public function deleteDeposit(int $id): void
    {
        $this->authorizeAction('delete');
        DB::transaction(function () use ($id) {
            $deposit = Deposit::lockForUpdate()->findOrFail($id);
            if ($deposit->applied_sale_id || Money::cents($deposit->deposit_amount) > 0 || $deposit->movements()->exists()) {
                throw ValidationException::withMessages(['deposit' => __('An advance with payments cannot be deleted.')]);
            }
            AuditLogger::log('deposit_deleted', __('Deposit receipt :ref deleted.', ['ref' => $deposit->reference_no]), $deposit);
            $deposit->delete();
        }, 3);
        session()->flash('message', __('Entry deleted.'));
    }

    private function authorizeAction(string $action): void
    {
        abort_unless(auth()->user()->hasRole('admin') || auth()->user()->hasPermissionTo("deposits:{$action}"), 403);
    }

    private function lockRegister(string $field): CashRegisterSession
    {
        $register = CashRegisterSession::where('status', 'open')->latest('opened_at')->lockForUpdate()->first();
        if (!$register || !$register->opened_at->isToday()) {
            throw ValidationException::withMessages([$field => __('Open today’s cash register before recording a payment.')]);
        }
        return $register;
    }

    private function recordPayment(CashRegisterSession $register, Deposit $deposit, string $kind, int $amount, string $method, ?string $reference, string $token): void
    {
        $reason = __('Customer advance :ref', ['ref' => $deposit->reference_no]);
        if (filled($reference)) {
            $reason .= ' · ' . trim($reference);
        }
        $register->moneyMovements()->create([
            'deposit_id' => $deposit->id,
            'posting_token' => $token,
            'deposit_payment_type' => $kind,
            'type' => 'in',
            'payment_method' => $method,
            'amount' => Money::amount($amount),
            'reason' => $reason,
            'user_id' => auth()->id(),
        ]);
    }

    public function printDepositReceipt(int $id, ?string $locale = null): void
    {
        $s = new DepositService();
        $url = $s->generateDepositReceipt($id, $locale);
        $this->dispatch('print-pdf', ['url' => $url]);
    }

    public function printDepositReceiptPos(int $id, ?string $locale = null): void
    {
        $deposit = Deposit::findOrFail($id);
        $printerManager = app(PrinterManagerService::class);
        $result = $printerManager->printPosDepositReceipt($deposit, $locale);

        try {
            $s = new DepositService();
            $url = $s->generateDepositReceipt($id, $locale);
            $this->dispatch('print-pdf', ['url' => $url]);
        } catch (\Throwable $e) {
            // Ignore preview fallback error
        }

        session()->flash($result['success'] ? 'message' : 'failed', $result['message']);
    }

    public function printDepositReceiptA4(int $id, ?string $locale = null): void
    {
        $s = new DepositService();
        $url = $s->generateDepositReceiptA4($id, $locale);
        $this->dispatch('print-pdf', ['url' => $url]);
    }

    public function render()
    {
        if (auth()->check() && !auth()->user()->hasRole('admin') && !auth()->user()->hasPermissionTo('deposits:read')) {
            return view('includes.unauthorized');
        }

        $query = Deposit::with(['customer', 'createdBy', 'movements', 'appliedSale'])->orderBy('created_at', 'desc');

        if (!empty($this->search)) {
            $term = trim($this->search);
            $query->where(function ($q) use ($term) {
                $q->where('reference_no', 'like', "%{$term}%")
                  ->orWhere('customer_name', 'like', "%{$term}%")
                  ->orWhere('customer_phone', 'like', "%{$term}%")
                  ->orWhere('item_description', 'like', "%{$term}%");
            });
        }

        if (!empty($this->status_filter)) {
            $query->where('status', $this->status_filter);
        }

        if (!empty($this->date_from)) {
            $query->whereDate('created_at', '>=', $this->date_from);
        }

        if (!empty($this->date_to)) {
            $query->whereDate('created_at', '<=', $this->date_to);
        }

        $deposits = $query->paginate(20);

        // Summary KPI Metrics
        $totalPendingCount = Deposit::where('status', 'pending')->count();
        $totalDepositCollected = Money::amount(Deposit::whereNull('applied_sale_id')->where('status', '!=', 'cancelled')->with('movements')->get()->sum(fn ($deposit) => $deposit->receivedCents()));
        $totalRemainingDue = Deposit::where('status', 'pending')->sum('remaining_balance');
        $totalCompletedCount = Deposit::where('status', 'completed')->count();

        $shop = Shop::first();
        $paymentMethods = PaymentMethod::where('is_active', true)->orderBy('sort_order')->get();

        return view('livewire.deposits.deposits', [
            'deposits' => $deposits,
            'totalPendingCount' => $totalPendingCount,
            'totalDepositCollected' => $totalDepositCollected,
            'totalRemainingDue' => $totalRemainingDue,
            'totalCompletedCount' => $totalCompletedCount,
            'shop' => $shop,
            'paymentMethods' => $paymentMethods,
        ]);
    }
}
