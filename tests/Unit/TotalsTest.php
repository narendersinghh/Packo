<?php

namespace Tests\Unit;

use App\Services\Totals;
use App\Support\India;
use PHPUnit\Framework\TestCase;

class TotalsTest extends TestCase
{
    private function line(int $rate, float $qty = 1, float $tax = 18, string $mode = 'forward'): array
    {
        return ['rate_paise' => $rate, 'qty' => $qty, 'tax_rate' => $tax, 'tax_mode' => $mode];
    }

    public function test_same_state_splits_tax_in_two_equal_halves(): void
    {
        $t = Totals::compute([$this->line(1000000)], 0, true)['totals'];
        $this->assertSame([90000, 90000, 0, 1180000], [$t['cgst_paise'], $t['sgst_paise'], $t['igst_paise'], $t['total_paise']]);
    }

    public function test_other_state_uses_igst(): void
    {
        $t = Totals::compute([$this->line(1000000)], 0, false)['totals'];
        $this->assertSame([0, 0, 180000], [$t['cgst_paise'], $t['sgst_paise'], $t['igst_paise']]);
    }

    public function test_discount_comes_off_before_tax_and_is_shared_fully(): void
    {
        $r = Totals::compute([$this->line(33333), $this->line(33333), $this->line(33334)], 10001, true);
        $this->assertSame(100000 - 10001, array_sum(array_column($r['lines'], 'taxable_paise')));
        $this->assertSame(89999, $r['totals']['taxable_paise']);
    }

    public function test_discount_is_never_lost_when_the_last_line_is_small(): void
    {
        for ($i = 0; $i < 300; $i++) {
            $lines = array_map(fn () => $this->line(mt_rand(0, 900)), range(1, mt_rand(1, 6)));
            $sum = array_sum(array_column($lines, 'rate_paise'));
            $discount = mt_rand(0, $sum);
            $r = Totals::compute($lines, $discount, false);
            $this->assertSame($sum - $discount, array_sum(array_column($r['lines'], 'taxable_paise')));
            $this->assertGreaterThanOrEqual(0, min(array_column($r['lines'], 'taxable_paise')));
        }
    }

    public function test_reverse_charge_and_exempt_lines_add_no_tax(): void
    {
        $t = Totals::compute([$this->line(1000000, 1, 5, 'reverse'), $this->line(500000, 1, 0, 'exempt')], 0, false)['totals'];
        $this->assertSame([0, 1500000], [$t['igst_paise'], $t['total_paise']]);
    }

    public function test_total_is_rounded_to_whole_rupees(): void
    {
        $t = Totals::compute([$this->line(12345)], 0, false)['totals'];
        $this->assertSame(0, $t['total_paise'] % 100);
        $this->assertSame($t['total_paise'], $t['taxable_paise'] + $t['igst_paise'] + $t['round_off_paise']);
    }

    public function test_indian_formats(): void
    {
        $this->assertSame('₹12,34,567.50', India::money(123456750));
        $this->assertSame('₹999', India::money(99900));
        $this->assertSame('-₹1,000', India::money(-100000));
        $this->assertSame('Rupees Twelve Lakh Thirty Four Thousand Five Hundred Sixty Seven Only', India::words(123456700));
        $this->assertSame('25-26', India::financialYear(new \DateTime('2026-03-31')));
        $this->assertSame('26-27', India::financialYear(new \DateTime('2026-04-01')));
    }
}
