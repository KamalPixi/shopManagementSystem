<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Services\Money;

class CashRegisterSession extends Model
{
    protected $guarded = [];

    protected $casts = [
        'opening_balance' => 'decimal:2',
        'closing_balance' => 'decimal:2',
        'expected_closing_balance' => 'decimal:2',
        'difference' => 'decimal:2',
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function closedBy()
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function sales()
    {
        return $this->hasMany(Sale::class, 'cash_register_session_id');
    }

    public function moneyMovements()
    {
        return $this->hasMany(MoneyMovement::class, 'cash_register_session_id');
    }

    public static function currentOpenSession($userId = null)
    {
        $query = self::where('status', 'open');
        if ($userId) {
            $query->where('user_id', $userId);
        }
        return $query->latest('opened_at')->first();
    }

    /**
     * Check if the currently open session was opened on a previous date (unclosed past day session)
     */
    public static function previousDayUnclosedSession($userId = null): ?self
    {
        $session = self::currentOpenSession($userId);
        if ($session && $session->opened_at->startOfDay()->lt(now()->startOfDay())) {
            return $session;
        }
        return null;
    }

    /**
     * Check if there is an active session opened today
     */
    public static function todayOpenSession($userId = null): ?self
    {
        $session = self::currentOpenSession($userId);
        if ($session && $session->opened_at->isToday()) {
            return $session;
        }
        return null;
    }

    /**
     * Calculate current expected cash in drawer
     */
    public function calculateExpectedCash(): float
    {
        if ($this->status === 'closed' && $this->expected_closing_balance !== null) {
            return (float) $this->expected_closing_balance;
        }
        return $this->expectedCashFrom($this->calculatePaymentBreakdown(), $this->calculateMethodMovementsBreakdown());
    }

    public function expectedCashFrom(array $payments, array $movements): float
    {
        if ($this->status === 'closed' && $this->expected_closing_balance !== null) {
            return (float) $this->expected_closing_balance;
        }

        return (Money::cents($this->opening_balance) + Money::cents($payments['cash']) + Money::cents($movements['cash']['net'])) / 100;
    }

    /**
     * Calculate Money Movements breakdown by payment method for this session
     */
    public function calculateMethodMovementsBreakdown(): array
    {
        $methods = ['cash', 'card', 'bank_transfer', 'other'];
        $result = [];

        foreach ($methods as $m) {
            $result[$m] = [
                'in' => 0.0,
                'out' => 0.0,
                'net' => 0.0,
            ];
        }

        $movements = $this->moneyMovements()->get();
        foreach ($movements as $movement) {
            $method = strtolower($movement->payment_method ?: 'cash');
            if (!isset($result[$method])) {
                $result[$method] = ['in' => 0.0, 'out' => 0.0, 'net' => 0.0];
            }
            $amt = Money::cents($movement->amount);
            if ($movement->type === 'in') {
                $result[$method]['in'] += $amt;
                $result[$method]['net'] += $amt;
            } else {
                $result[$method]['out'] += $amt;
                $result[$method]['net'] -= $amt;
            }
        }

        return array_map(fn ($row) => array_map(fn ($cents) => $cents / 100, $row), $result);
    }

    /**
     * Calculate payment method breakdown for all sales in this session
     */
    public function calculatePaymentBreakdown(): array
    {
        $breakdown = array_fill_keys(['cash', 'card', 'bank_transfer', 'other', 'advance', 'total_sales', 'non_cash_total'], 0);
        foreach ($this->sales()->with('payments')->get() as $sale) {
            $breakdown['total_sales'] += Money::cents($sale->total_price);
            foreach ($sale->paymentAmounts() as $method => $cents) {
                if (in_array($method, ['total_sales', 'non_cash_total'], true)) {
                    $method = 'other';
                }
                $breakdown[$method] = ($breakdown[$method] ?? 0) + $cents;
                if ($method !== 'cash' && $method !== 'advance') {
                    $breakdown['non_cash_total'] += $cents;
                }
            }
        }

        return array_map(fn ($cents) => $cents / 100, $breakdown);
    }
}
