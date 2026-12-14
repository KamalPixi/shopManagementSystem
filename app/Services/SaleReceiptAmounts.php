<?php

namespace App\Services;

use App\Models\Sale;

final class SaleReceiptAmounts
{
    public static function forSale(Sale $sale): array
    {
        $exclusive = $sale->usesTaxExclusivePrices();
        $taxableTotal = $sale->saleItems->where('is_vatable', true)->sum(fn ($item) => Money::cents($item->total));
        $rate = $sale->recordedTaxRate() / 100;
        $saleVat = Money::cents($sale->gst);

        $taxableSoFar = $legacyVatAllocated = 0;
        $rows = [];
        foreach ($sale->saleItems as $item) {
            $vat = Money::cents($item->vat_amount);
            if ($item->is_vatable && $item->vat_amount === null && $taxableTotal > 0) {
                $taxableSoFar += Money::cents($item->total);
                $cumulativeVat = (int) round($saleVat * ($taxableSoFar / $taxableTotal));
                $vat = $cumulativeVat - $legacyVatAllocated;
                $legacyVatAllocated = $cumulativeVat;
            }

            $price = (float) $item->price;
            $rows[] = [
                'unit_net' => !$exclusive && $item->is_vatable ? $price * (1 - $rate) : $price,
                'vat' => $vat / 100,
                'total' => (Money::cents($item->total) + ($exclusive ? $vat : 0)) / 100,
            ];
        }

        return $rows;
    }
}
