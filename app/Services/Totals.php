<?php

namespace App\Services;

class Totals
{
    /**
     * GST totals in paise. The discount is shared across lines before tax, so tax is charged on what is
     * actually billed. Reverse-charge and exempt lines carry no tax on the document.
     *
     * @param  array<int, array{qty: float|string, rate_paise: int, tax_rate: float|string, tax_mode: string}>  $lines
     */
    public static function compute(array $lines, int $discount, bool $sameState): array
    {
        $amounts = array_map(fn ($l) => (int) round((float) $l['qty'] * (int) $l['rate_paise']), $lines);
        $subtotal = array_sum($amounts);
        $discount = max(0, min($discount, $subtotal));
        $left = $discount;
        $cgst = $sgst = $igst = 0;
        $lines = array_values($lines);
        $amounts = array_values($amounts);
        $last = count($lines) - 1;

        foreach ($lines as $i => &$line) {
            $share = $i === $last ? $left : ($subtotal ? intdiv($discount * $amounts[$i], $subtotal) : 0);
            $share = min($share, $amounts[$i]);
            $left -= $share;
            $line['amount_paise'] = $amounts[$i];
            $line['taxable_paise'] = $amounts[$i] - $share;
        }
        unset($line);
        // Whole-paise division can leave a few paise that did not fit on the last line.
        for ($i = 0; $left > 0 && $i <= $last; $i++) {
            $extra = min($left, $lines[$i]['taxable_paise']);
            $lines[$i]['taxable_paise'] -= $extra;
            $left -= $extra;
        }

        foreach ($lines as $line) {
            $rate = $line['tax_mode'] === 'forward' ? (float) $line['tax_rate'] : 0.0;
            if ($sameState) {
                $half = (int) round($line['taxable_paise'] * $rate / 200);
                $cgst += $half;
                $sgst += $half;
            } else {
                $igst += (int) round($line['taxable_paise'] * $rate / 100);
            }
        }

        $taxable = $subtotal - $discount;
        $exact = $taxable + $cgst + $sgst + $igst;
        $total = (int) round($exact / 100) * 100;

        return ['lines' => $lines, 'totals' => [
            'subtotal_paise' => $subtotal, 'discount_paise' => $discount, 'taxable_paise' => $taxable,
            'cgst_paise' => $cgst, 'sgst_paise' => $sgst, 'igst_paise' => $igst,
            'round_off_paise' => $total - $exact, 'total_paise' => $total,
        ]];
    }
}
