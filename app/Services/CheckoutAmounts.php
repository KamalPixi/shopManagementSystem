<?php

namespace App\Services;

use App\Models\PaymentMethod;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class CheckoutAmounts
{
    public const MONEY_RULE = 'required|numeric|decimal:0,2|min:0|max:99999999.99';
    public const QUANTITY_RULE = 'required|integer|min:1|max:2147483647';
    private const MAX_CENTS = 9999999999;

    public static function calculate(array $items, float $taxRate, bool $taxExclusive = false): array
    {
        $gross = $discount = $vat = 0;
        foreach ($items as $key => $item) {
            $unitCents = min(self::MAX_CENTS, max(0, Money::cents($item['price'] ?? 0)));
            $quantity = min(2147483647, max(0, (int) ($item['quantity'] ?? 0)));
            // Preserve an out-of-range total for validation without overflowing integer cents.
            $lineGross = (int) min(2 * self::MAX_CENTS + 1, $unitCents * $quantity);
            $lineDiscount = min(self::MAX_CENTS, max(0, Money::cents($item['discount'] ?? 0)));
            $lineTotal = $lineGross - $lineDiscount;
            $lineVat = !empty($item['is_vatable']) ? (int) round($lineTotal * $taxRate / 100) : 0;
            if (isset($item['original_vat']) && $lineTotal === $item['original_total']
                && (bool) $item['is_vatable'] === $item['original_taxable']) {
                $lineVat = $item['original_vat'];
            }

            $items[$key]['total'] = Money::amount($lineTotal);
            $items[$key]['vat_amount'] = Money::amount($lineVat);
            $gross += $lineGross;
            $discount += $lineDiscount;
            $vat += $lineVat;
        }

        return [
            'items' => $items,
            'subtotal' => Money::amount($gross - ($taxExclusive ? 0 : $vat)),
            'discount' => Money::amount($discount),
            'gst' => Money::amount($vat),
            'grand_total' => Money::amount($gross - $discount + ($taxExclusive ? $vat : 0)),
        ];
    }

    public static function validateTotals(array $totals): void
    {
        foreach ($totals['items'] as $key => $item) {
            if (Money::cents($item['total']) < 0) {
                throw ValidationException::withMessages([
                    "sale_items.{$key}.discount" => __('The discount cannot exceed the line price.'),
                ]);
            }
        }
        if (Money::cents($totals['grand_total']) > self::MAX_CENTS) {
            throw ValidationException::withMessages(['sale_items' => __('The order total is too large.')]);
        }
    }

    public static function payments(array $allocations, int $amountDue, array $existingMethods = []): array
    {
        $methods = PaymentMethod::where('is_active', true)->pluck('code')->merge($existingMethods)->all();
        $payments = [];
        $total = 0;
        foreach ($allocations as $method => $allocation) {
            Validator::make(['method' => $method, 'payment' => $allocation], [
                'method' => ['required', Rule::in($methods)],
                'payment' => 'required|array',
                'payment.amount' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
                'payment.reference' => 'nullable|string|max:255',
            ])->validate();

            $amount = Money::cents($allocation['amount'] ?? 0);
            if ($amount === 0) {
                continue;
            }
            $reference = trim($allocation['reference'] ?? '');
            if ($method === 'other' && $reference === '') {
                throw ValidationException::withMessages(['split_payments' => __('Enter a reference for Other payments.')]);
            }
            $payments[] = ['payment_method' => $method, 'amount' => Money::amount($amount), 'reference' => $reference ?: null];
            $total += $amount;
        }

        if ($total !== $amountDue) {
            throw ValidationException::withMessages([
                'split_payments' => __('Total payments (:paid) must equal the sale grand total (:total). Remaining: :rem', [
                    'paid' => Money::amount($total),
                    'total' => Money::amount($amountDue),
                    'rem' => Money::amount($amountDue - $total),
                ]),
            ]);
        }
        return $payments;
    }
}
