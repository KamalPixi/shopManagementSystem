<?php

namespace App\Livewire;

use Livewire\Component;
use Livewire\WithPagination;
use Livewire\WithFileUploads;
use App\Models\MoneyMovement;
use App\Models\MoneyCategory;
use App\Models\CashRegisterSession;
use App\Models\Shop;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

class MoneyMovements extends Component
{
    use WithPagination, WithFileUploads;

    // Entry Form
    public $type = 'in'; // 'in' or 'out'
    public $payment_method = 'cash'; // 'cash', 'card', 'bank_transfer', 'other'
    public $amount = '';
    public $money_category_id = '';
    public $reason = '';
    public $attachment;

    // Category Management Modal
    public $showCategoryModal = false;
    public $editingCategoryId = null;
    public $category_name = '';
    public $category_type = 'both';
    public $category_description = '';

    // Filters
    public $filter_type = '';
    public $filter_payment_method = '';
    public $filter_category_id = '';
    public $filter_user_id = '';
    public $filter_start_date = '';
    public $filter_end_date = '';

    protected function rules()
    {
        if ($this->type === 'in') {
            // Money In requires selecting a category as specified: "at money adding in business must slect the category"
            return [
                'type' => 'required|in:in,out',
                'payment_method' => 'required|in:cash,card,bank_transfer,other',
                'amount' => 'required|numeric|decimal:0,2|min:0.01|max:99999999.99',
                'money_category_id' => 'required|exists:money_categories,id',
                'reason' => 'required|string|max:1000',
                'attachment' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:2048',
            ];
        } else {
            // Money Out requires entering reason: "anyone can take ourt money from business and enter the resone, so admin knows who ttok moaney and why, and when"
            return [
                'type' => 'required|in:in,out',
                'payment_method' => 'required|in:cash,card,bank_transfer,other',
                'amount' => 'required|numeric|decimal:0,2|min:0.01|max:99999999.99',
                'money_category_id' => 'nullable|exists:money_categories,id',
                'reason' => 'required|string|max:1000',
                'attachment' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:2048',
            ];
        }
    }

    public function mount()
    {
        $this->filter_start_date = date('Y-m-01'); // start of current month
        $this->filter_end_date = date('Y-m-d');
    }

    public function setType($type)
    {
        $this->type = $type;
        $this->money_category_id = '';
    }

    public function recordMovement()
    {
        if (!auth()->user()->hasPermissionTo('money-movements:create')) {
            session()->flash('failed', __('Access denied!'));
            return;
        }

        $currentSession = CashRegisterSession::todayOpenSession();
        if (!$currentSession) {
            session()->flash('failed', __('Open the cash register before recording a cash movement.'));
            return;
        }

        $this->validate();

        $attachmentPath = null;
        if ($this->attachment) {
            $directory = 'uploads/movements';
            if (!is_dir(public_path($directory))) {
                mkdir(public_path($directory), 0755, true);
            }
            $ext = $this->attachment->getClientOriginalExtension();
            $filename = Str::random(40) . '.' . $ext;
            $attachmentPath = $this->attachment->storeAs($directory, $filename, 'public_direct');
        }

        try {
            $movement = DB::transaction(function () use ($currentSession, $attachmentPath) {
                $register = CashRegisterSession::whereKey($currentSession->id)->lockForUpdate()->first();
                if (!$register || $register->status !== 'open' || !$register->opened_at->isToday()) {
                    throw ValidationException::withMessages(['amount' => __('Open today’s cash register before recording a payment.')]);
                }
                return $register->moneyMovements()->create([
                    'type' => $this->type,
                    'payment_method' => $this->payment_method,
                    'amount' => Money::amount(Money::cents($this->amount)),
                    'money_category_id' => $this->money_category_id ?: null,
                    'reason' => trim($this->reason),
                    'user_id' => auth()->id(),
                    'attachment' => $attachmentPath,
                ]);
            }, 3);
        } catch (\Throwable $exception) {
            if ($attachmentPath) {
                Storage::disk('public_direct')->delete($attachmentPath);
            }
            throw $exception;
        }

        $catName = $movement->category?->name ?? 'General';
        $methodLabel = match($this->payment_method) {
            'card' => __('Card'),
            'bank_transfer' => __('Bank transfer'),
            'other' => __('Other'),
            default => __('Cash'),
        };
        $action = $this->type === 'in' ? 'money_in' : 'money_out';
        $desc = $this->type === 'in'
            ? __(':user added :amount via :method (Source: :cat). Reason: :reason', [
                'user' => auth()->user()->name,
                'amount' => number_format($this->amount, 2),
                'method' => $methodLabel,
                'cat' => $catName,
                'reason' => $this->reason
            ])
            : __(':user took out :amount via :method. Reason: :reason', [
                'user' => auth()->user()->name,
                'amount' => number_format($this->amount, 2),
                'method' => $methodLabel,
                'reason' => $this->reason
            ]);

        AuditLogger::log($action, $desc, $movement, [
            'type' => $this->type,
            'payment_method' => $this->payment_method,
            'amount' => $this->amount,
            'category' => $catName,
            'reason' => $this->reason
        ]);

        $this->reset(['amount', 'reason', 'money_category_id', 'attachment']);
        $this->payment_method = 'cash';
        session()->flash('success', __('Money entry recorded successfully.'));
    }

    public function addUnassignedToDrawer($id)
    {
        if (!auth()->user()->hasPermissionTo('money-movements:create')) {
            session()->flash('failed', __('Access denied!'));
            return;
        }

        $currentSession = CashRegisterSession::todayOpenSession();
        if (!$currentSession) {
            session()->flash('failed', __('Open the cash register before recording a cash movement.'));
            return;
        }

        DB::transaction(function () use ($currentSession, $id) {
            $register = CashRegisterSession::whereKey($currentSession->id)->lockForUpdate()->first();
            if (!$register || $register->status !== 'open' || !$register->opened_at->isToday()) {
                throw ValidationException::withMessages(['movement' => __('Open today’s cash register before recording a payment.')]);
            }
            $movement = MoneyMovement::whereNull('cash_register_session_id')->lockForUpdate()->findOrFail($id);
            $movement->update(['cash_register_session_id' => $register->id]);
            AuditLogger::log('money_movement_assigned_to_register', __('Cash movement assigned to the current register.'), $movement, [
                'cash_register_session_id' => $register->id,
            ]);
        }, 3);

        session()->flash('success', __('Cash movement added to the current drawer.'));
    }

    public function openCategoryModal()
    {
        $this->reset(['editingCategoryId', 'category_name', 'category_type', 'category_description']);
        $this->category_type = 'both';
        $this->showCategoryModal = true;
    }

    public function closeCategoryModal()
    {
        $this->reset(['editingCategoryId', 'category_name', 'category_type', 'category_description']);
        $this->showCategoryModal = false;
    }

    public function editCategory($id)
    {
        $cat = MoneyCategory::findOrFail($id);
        $this->editingCategoryId = $cat->id;
        $this->category_name = $cat->name;
        $this->category_type = $cat->type;
        $this->category_description = $cat->description ?? '';
    }

    public function cancelEditCategory()
    {
        $this->reset(['editingCategoryId', 'category_name', 'category_type', 'category_description']);
        $this->category_type = 'both';
    }

    public function saveCategory()
    {
        $this->validate([
            'category_name' => 'required|string|max:255',
            'category_type' => 'required|in:in,out,both',
            'category_description' => 'nullable|string|max:500',
        ]);

        if ($this->editingCategoryId) {
            $cat = MoneyCategory::findOrFail($this->editingCategoryId);
            $oldName = $cat->name;
            $cat->update([
                'name' => trim($this->category_name),
                'type' => $this->category_type,
                'description' => trim($this->category_description),
            ]);

            AuditLogger::log(
                'updated_money_category',
                __(':user updated money category [:name]', ['user' => auth()->user()->name, 'name' => $cat->name]),
                $cat,
                ['old_name' => $oldName, 'new_name' => $cat->name, 'type' => $cat->type]
            );

            $this->cancelEditCategory();
            session()->flash('category_success', __('Money category updated successfully.'));
        } else {
            $cat = MoneyCategory::create([
                'name' => trim($this->category_name),
                'type' => $this->category_type,
                'description' => trim($this->category_description),
                'created_by' => auth()->id(),
            ]);

            AuditLogger::log(
                'created_money_category',
                __(':user created money category [:name]', ['user' => auth()->user()->name, 'name' => $cat->name]),
                $cat
            );

            $this->reset(['editingCategoryId', 'category_name', 'category_type', 'category_description']);
            $this->category_type = 'both';
            session()->flash('category_success', __('Money category created successfully.'));
        }
    }

    public function deleteCategory($id)
    {
        $cat = MoneyCategory::findOrFail($id);
        $catName = $cat->name;

        // If currently editing this category, cancel editing first
        if ($this->editingCategoryId === $id) {
            $this->cancelEditCategory();
        }

        $cat->delete();

        AuditLogger::log(
            'deleted_money_category',
            __(':user deleted money category [:name]', ['user' => auth()->user()->name, 'name' => $catName])
        );

        session()->flash('category_success', __('Category deleted successfully.'));
    }

    public function deleteMovement($id)
    {
        if (!auth()->user()->hasRole('admin') && !auth()->user()->hasPermissionTo('money-movements:delete')) {
            session()->flash('failed', __('Access denied!'));
            return;
        }

        $deleted = DB::transaction(function () use ($id) {
            $movement = MoneyMovement::lockForUpdate()->findOrFail($id);
            $register = $movement->cashRegisterSession()->lockForUpdate()->first();
            if ($register?->status === 'closed' || $movement->deposit_id || $movement->product_purchase_id) {
                return false;
            }
            $movement->delete();
            AuditLogger::log('deleted_money_movement', __('Deleted money entry of :amount (:type).', [
                'amount' => $movement->amount,
                'type' => $movement->type,
            ]), null, ['movement_id' => $movement->id]);
            return true;
        }, 3);

        if ($deleted) {
            session()->flash('success', __('Entry deleted.'));
        } else {
            session()->flash('failed', __('This payment is linked to a financial record or a closed register.'));
        }
    }

    protected function buildMovementsQuery()
    {
        $query = MoneyMovement::with(['user', 'category', 'cashRegisterSession'])->latest();

        if (!empty($this->filter_type)) {
            $query->where('type', $this->filter_type);
        }

        if (!empty($this->filter_payment_method)) {
            $query->where('payment_method', $this->filter_payment_method);
        }

        if (!empty($this->filter_category_id)) {
            $query->where('money_category_id', $this->filter_category_id);
        }

        if (!empty($this->filter_user_id)) {
            $query->where('user_id', $this->filter_user_id);
        }

        if (!empty($this->filter_start_date)) {
            $query->whereDate('created_at', '>=', $this->filter_start_date);
        }

        if (!empty($this->filter_end_date)) {
            $query->whereDate('created_at', '<=', $this->filter_end_date);
        }

        return $query;
    }

    public function printReport()
    {
        $movements = $this->buildMovementsQuery()->get();

        $totalIn = (float) $movements->where('type', 'in')->sum('amount');
        $totalOut = (float) $movements->where('type', 'out')->sum('amount');
        $netCash = $totalIn - $totalOut;

        $categoryBreakdown = ['in' => [], 'out' => []];
        $methodBreakdown = [
            'cash' => ['in' => 0.0, 'out' => 0.0, 'net' => 0.0],
            'card' => ['in' => 0.0, 'out' => 0.0, 'net' => 0.0],
            'bank_transfer' => ['in' => 0.0, 'out' => 0.0, 'net' => 0.0],
            'other' => ['in' => 0.0, 'out' => 0.0, 'net' => 0.0],
        ];

        foreach ($movements as $m) {
            $catName = $m->category?->name ?? __('Uncategorized');
            $categoryBreakdown[$m->type][$catName] = ($categoryBreakdown[$m->type][$catName] ?? 0) + (float) $m->amount;

            $meth = strtolower($m->payment_method ?: 'cash');
            if (!isset($methodBreakdown[$meth])) {
                $methodBreakdown[$meth] = ['in' => 0.0, 'out' => 0.0, 'net' => 0.0];
            }
            $amt = (float) $m->amount;
            if ($m->type === 'in') {
                $methodBreakdown[$meth]['in'] += $amt;
                $methodBreakdown[$meth]['net'] += $amt;
            } else {
                $methodBreakdown[$meth]['out'] += $amt;
                $methodBreakdown[$meth]['net'] -= $amt;
            }
        }

        $selectedCategory = !empty($this->filter_category_id)
            ? MoneyCategory::find($this->filter_category_id)?->name
            : null;

        $selectedUser = !empty($this->filter_user_id)
            ? User::find($this->filter_user_id)?->name
            : null;

        $filterTypeLabel = match ($this->filter_type) {
            'in' => __('Cash In'),
            'out' => __('Cash Out'),
            default => __('All Types'),
        };

        $filterMethodLabel = match ($this->filter_payment_method) {
            'cash' => __('Cash'),
            'card' => __('Card'),
            'bank_transfer' => __('Bank transfer'),
            'other' => __('Other'),
            default => __('All Methods'),
        };

        $shop = Shop::first();

        $data = [
            'movements' => $movements,
            'shop' => $shop,
            'locale' => app()->getLocale(),
            'totalIn' => $totalIn,
            'totalOut' => $totalOut,
            'netCash' => $netCash,
            'totalCount' => $movements->count(),
            'categoryBreakdown' => $categoryBreakdown,
            'methodBreakdown' => $methodBreakdown,
            'filter_type_label' => $filterTypeLabel,
            'filter_method_label' => $filterMethodLabel,
            'filter_category_name' => $selectedCategory ? __($selectedCategory) : null,
            'filter_user_name' => $selectedUser,
            'filter_start_date' => $this->filter_start_date,
            'filter_end_date' => $this->filter_end_date,
            'print_date' => date('d/m/Y H:i'),
        ];

        $service = new \App\Services\MoneyMovementPdfService();
        $url = $service->generateMovementHistoryPdf($data);

        $this->dispatch('print-pdf', ['url' => $url]);
    }

    public function render()
    {
        $currentSession = CashRegisterSession::todayOpenSession();
        $query = $this->buildMovementsQuery();

        // Totals for filtered period
        $statsQuery = clone $query;
        $totalIn = (float) (clone $statsQuery)->where('type', 'in')->sum('amount');
        $totalOut = (float) (clone $statsQuery)->where('type', 'out')->sum('amount');
        $netCash = $totalIn - $totalOut;

        $methodBreakdown = [
            'cash' => ['in' => 0.0, 'out' => 0.0, 'net' => 0.0],
            'card' => ['in' => 0.0, 'out' => 0.0, 'net' => 0.0],
            'bank_transfer' => ['in' => 0.0, 'out' => 0.0, 'net' => 0.0],
            'other' => ['in' => 0.0, 'out' => 0.0, 'net' => 0.0],
        ];

        $allFiltered = (clone $statsQuery)->get();
        foreach ($allFiltered as $m) {
            $meth = strtolower($m->payment_method ?: 'cash');
            if (!isset($methodBreakdown[$meth])) {
                $methodBreakdown[$meth] = ['in' => 0.0, 'out' => 0.0, 'net' => 0.0];
            }
            $amt = (float) $m->amount;
            if ($m->type === 'in') {
                $methodBreakdown[$meth]['in'] += $amt;
                $methodBreakdown[$meth]['net'] += $amt;
            } else {
                $methodBreakdown[$meth]['out'] += $amt;
                $methodBreakdown[$meth]['net'] -= $amt;
            }
        }

        $inCategories = MoneyCategory::whereIn('type', ['in', 'both'])->orderBy('name')->get();
        $outCategories = MoneyCategory::whereIn('type', ['out', 'both'])->orderBy('name')->get();
        $allCategories = MoneyCategory::orderBy('name')->get();

        return view('livewire.money-movements', [
            'movements' => $query->paginate(20),
            'totalIn' => $totalIn,
            'totalOut' => $totalOut,
            'netCash' => $netCash,
            'methodBreakdown' => $methodBreakdown,
            'inCategories' => $inCategories,
            'outCategories' => $outCategories,
            'allCategories' => $allCategories,
            'users' => User::all(),
            'shop' => Shop::first(),
            'currentSession' => $currentSession,
            'expectedCash' => $currentSession?->calculateExpectedCash(),
            'unassignedCount' => MoneyMovement::whereNull('cash_register_session_id')->count(),
        ]);
    }
}
