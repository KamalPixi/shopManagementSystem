<?php

namespace App\Services;

use App\Models\CashRegisterSession;
use App\Models\PaymentMethod;
use App\Models\MoneyMovement;
use App\Models\Product;
use App\Models\ProductPurchase;
use Illuminate\Validation\ValidationException;

final class PurchaseService
{
    public static function recordReceipt(Product $product, array $lines, array $details, ?CashRegisterSession $register): void
    {
        $groups = collect($lines)->where('quantity', '>', 0)->groupBy('supplier_id');
        $paid = Money::cents($details['paid_amount'] ?? 0);
        if ($paid > 0 && $groups->count() !== 1) {
            throw ValidationException::withMessages(['paid_amount' => __('Record payments separately for each supplier purchase.')]);
        }

        foreach ($groups as $group) {
            $quantity = $group->sum('quantity');
            $total = $group->sum(fn ($line) => Money::cents($line['purchase_price']) * $line['quantity']);
            $purchase = $product->productPurchases()->create([
                'supplier_id' => $group->first()['supplier_id'],
                'purchase_date' => $details['purchase_date'] ?: today(),
                'purchase_price' => Money::amount((int) round($total / $quantity)),
                'sale_price' => $details['sale_price'],
                'quantity' => $quantity,
                'attributes_and_values' => $details['attributes_and_values'],
                'total_cost' => Money::amount($total),
                'paid_amount' => '0.00',
                'payment_status' => $total === 0 ? 'paid' : 'unpaid',
                'created_by' => auth()->id(),
            ]);
            $purchase->items()->createMany($group->all());

            if ($paid > 0) {
                self::recordPayment($purchase, $paid, $details['payment_method_id'] ?? null, $details['payment_reference'] ?? null, $register);
            }
        }
    }

    public static function registerForPayment(int $amount): ?CashRegisterSession
    {
        if ($amount === 0) {
            return null;
        }

        $register = CashRegisterSession::where('status', 'open')->latest('opened_at')->lockForUpdate()->first();
        if (!$register || !$register->opened_at->isToday()) {
            throw ValidationException::withMessages(['paid_amount' => __('Open today’s cash register before recording a payment.')]);
        }
        return $register;
    }

    public static function recordPayment(
        ProductPurchase $purchase,
        int $amount,
        ?int $methodId,
        ?string $reference,
        CashRegisterSession $register,
        ?string $postingToken = null
    ): void {
        if ($postingToken && MoneyMovement::where('posting_token', $postingToken)->exists()) {
            return;
        }
        $method = PaymentMethod::where('is_active', true)->find($methodId);
        if (!$method) {
            throw ValidationException::withMessages(['payment_method_id' => __('Select the payment method used.')]);
        }
        if ($amount <= 0 || $amount > $purchase->balanceCents() || $amount + Money::cents($purchase->paid_amount) > 9999999999) {
            throw ValidationException::withMessages(['paid_amount' => __('Enter an amount within the outstanding supplier balance.')]);
        }

        $register->moneyMovements()->create([
            'product_purchase_id' => $purchase->id,
            'posting_token' => $postingToken,
            'type' => 'out',
            'payment_method' => $method->code,
            'amount' => Money::amount($amount),
            'reason' => __('Supplier payment for purchase #:id', ['id' => $purchase->id]) . ($reference ? ' · ' . $reference : ''),
            'user_id' => auth()->id(),
        ]);

        $purchase->update([
            'paid_amount' => Money::amount(Money::cents($purchase->paid_amount) + $amount),
            'payment_method_id' => $method->id,
            'payment_reference' => $reference,
            'payment_status' => $purchase->balanceCents() === $amount ? 'paid' : 'partial',
        ]);
    }
}
