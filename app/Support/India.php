<?php

namespace App\Support;

class India
{
    /** GST state codes. */
    public const STATES = [
        '01' => 'Jammu and Kashmir', '02' => 'Himachal Pradesh', '03' => 'Punjab', '04' => 'Chandigarh', '05' => 'Uttarakhand', '06' => 'Haryana',
        '07' => 'Delhi', '08' => 'Rajasthan', '09' => 'Uttar Pradesh', '10' => 'Bihar', '11' => 'Sikkim', '12' => 'Arunachal Pradesh',
        '13' => 'Nagaland', '14' => 'Manipur', '15' => 'Mizoram', '16' => 'Tripura', '17' => 'Meghalaya', '18' => 'Assam', '19' => 'West Bengal',
        '20' => 'Jharkhand', '21' => 'Odisha', '22' => 'Chhattisgarh', '23' => 'Madhya Pradesh', '24' => 'Gujarat',
        '26' => 'Dadra and Nagar Haveli and Daman and Diu', '27' => 'Maharashtra', '29' => 'Karnataka', '30' => 'Goa', '31' => 'Lakshadweep',
        '32' => 'Kerala', '33' => 'Tamil Nadu', '34' => 'Puducherry', '35' => 'Andaman and Nicobar Islands', '36' => 'Telangana',
        '37' => 'Andhra Pradesh', '38' => 'Ladakh', '97' => 'Other Territory',
    ];

    public const GSTIN = '/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/';

    /** Financial year of a date, such as "26-27". */
    public static function financialYear(\DateTimeInterface $date): string
    {
        $start = (int) $date->format('n') >= 4 ? (int) $date->format('y') : (int) $date->format('y') - 1;

        return sprintf('%02d-%02d', $start, ($start + 1) % 100);
    }

    /** "₹1,23,456" or "₹1,23,456.50" from paise. */
    public static function money(int $paise): string
    {
        $rupees = (string) intdiv(abs($paise), 100);
        $last = substr($rupees, -3);
        $rest = substr($rupees, 0, -3);
        $grouped = $rest === '' ? $last : preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest).','.$last;
        $fraction = abs($paise) % 100;

        return ($paise < 0 ? '-' : '').'₹'.$grouped.($fraction ? sprintf('.%02d', $fraction) : '');
    }

    public static function words(int $paise): string
    {
        $rupees = intdiv($paise, 100);
        $text = $rupees === 0 ? 'Zero' : self::number($rupees);
        $fraction = $paise % 100;

        return 'Rupees '.$text.($fraction ? ' and '.self::number($fraction).' Paise' : '').' Only';
    }

    private static function number(int $n): string
    {
        $small = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen',
            'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
        $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
        foreach ([10000000 => 'Crore', 100000 => 'Lakh', 1000 => 'Thousand', 100 => 'Hundred'] as $size => $name) {
            if ($n >= $size) {
                return trim(self::number(intdiv($n, $size)).' '.$name.' '.self::number($n % $size));
            }
        }

        return $n < 20 ? $small[$n] : trim($tens[intdiv($n, 10)].' '.$small[$n % 10]);
    }
}
