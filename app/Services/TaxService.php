<?php

namespace App\Services;

use App\Models\Outlet;
use App\Models\Setting;

class TaxService
{
    public function getDefaultRate(?Outlet $outlet = null): float
    {
        return (float) Setting::getForOutlet('tax_default_rate', $outlet, '11.00');
    }

    public function calculateLineItem(int $lineTotal, string $taxType = 'exclusive', float $taxRate = 0): array
    {
        if ($taxRate <= 0) {
            return [
                'tax_amount' => 0,
                'tax_rate' => $taxRate,
                'line_total_before_tax' => $lineTotal,
                'line_total_after_tax' => $lineTotal,
            ];
        }

        if ($taxType === 'inclusive') {
            $taxAmount = (int) round($lineTotal - ($lineTotal / (1 + $taxRate / 100)));
            $beforeTax = $lineTotal - $taxAmount;
        } else {
            $taxAmount = (int) round($lineTotal * $taxRate / 100);
            $beforeTax = $lineTotal;
        }

        return [
            'tax_amount' => $taxAmount,
            'tax_rate' => $taxRate,
            'line_total_before_tax' => $beforeTax,
            'line_total_after_tax' => $beforeTax + $taxAmount,
        ];
    }

    /**
     * Porsi PPN yang sudah termasuk di dalam nilai baris inclusive.
     * Profit baris inclusive dihitung dari nilai bersih
     * (lineTotal - nilai ini), bukan harga termasuk pajak.
     */
    public function inclusiveTaxAmount(int $lineTotal, string $taxType = 'exclusive', float $taxRate = 0): int
    {
        if ($taxType !== 'inclusive' || $taxRate <= 0) {
            return 0;
        }

        return $this->calculateLineItem($lineTotal, $taxType, $taxRate)['tax_amount'];
    }

    public function calculateTransactionTax(array $items, float $defaultRate): array
    {
        $taxTotal = 0;
        $exclusiveTotal = 0;
        $inclusiveTotal = 0;
        $result = [];
        $rate = $defaultRate;

        foreach ($items as $item) {
            $lineTotal = (int) ($item['line_total'] ?? $item['price'] ?? 0);
            $itemTaxType = $item['tax_type'] ?? 'exclusive';
            $itemTaxRate = (float) ($item['tax_rate'] ?? $defaultRate);

            $taxResult = $this->calculateLineItem($lineTotal, $itemTaxType, $itemTaxRate);

            $taxTotal += $taxResult['tax_amount'];
            if ($itemTaxType === 'inclusive') {
                $inclusiveTotal += $taxResult['tax_amount'];
            } else {
                $exclusiveTotal += $taxResult['tax_amount'];
            }
            $result[] = [
                ...$item,
                ...$taxResult,
            ];

            if ($itemTaxRate > 0) {
                $rate = $itemTaxRate;
            }
        }

        return [
            'tax_total' => $taxTotal,
            'tax_exclusive_total' => $exclusiveTotal,
            'tax_inclusive_total' => $inclusiveTotal,
            'tax_rate' => $rate,
            'items' => $result,
        ];
    }
}
