<?php

namespace App\Services;

/**
 * Rules for the WhatsApp AI agent that do not depend on the model. Every answer passes here before it can be sent
 * or shown as a suggestion. It would rather stop a harmless answer than let a price through: a stopped answer goes to a person.
 */
class ReplyGuard
{
    private const PRICE = '/[₹$€£]|\b(rs|inr|usd|rupees?|rupay\w*|rupiy\w*|rupa?ye|paisa|paise|price[sd]?|pricing|costs?|costing|charges?|chargeable|fees?|tariffs?|rates?|quot(e|es|ed|ation|ations)|estimat\w*|'
        .'discount\w*|offers?|cheap\w*|lowest|afford\w*|budget\w*|bill|bills|billing|percent|kharch\w*|kimat|keemat|qeemat|daam|dam|bhav|bhaav|chhoot|free of|for free|free (packing|storage|delivery|service|pickup|insurance|transport)|(is|are|be) free|muft|'
        .'hundreds?|thousands?|lakhs?|lacs?|crores?|hazaa?r|hajaa?r|bucks|grand|per (km|kilomet\w+|cft|item|box|floor|bhk|trip|hour|day|person))\b|'
        .'\d\s*((k|rs|lakhs?|lacs?|thousand|hundred|only)\b|\/-)|%|रुपय|रुपए|रूपय|रु\.|पैस|कीमत|किंमत|दाम|भाव|खर्च|शुल्क|छूट|सस्त|मुफ्त|हजार|लाख|सौ\s|कोटेशन|डिस्काउंट|रेट|प्रतिशत|चार्ज/iu';

    /** The agent books nothing, so it must not say that something is booked. */
    private const BOOKING = '/\b(booked|reserved|confirmed|we (will|shall) (arrive|come|reach(?! out)|send (a|the|our) (truck|team|crew))|(is|are|been) (scheduled|fixed|finali[sz]ed)|guarantee\w*|promise\w*|book kar|booking (is|ho))\b|बुक (हो|कर)|पक्क[ाी]|गारंटी/iu';

    /**
     * Why this answer may not be used: price, booking, language, link, long or empty. Null when it may.
     *
     * @param array $details the move details of this chat; their PIN codes and house numbers are not amounts
     */
    public static function stops(string $reply, string $facts = '', array $details = []): ?string
    {
        $text = self::plain($reply);
        if ($text === '') {
            return 'empty';
        }
        // The price rule below knows English, Hindi and Hinglish. An answer in any other script cannot be checked, so a person writes it.
        if (preg_match('/[^\p{Latin}\p{Devanagari}\p{Common}\p{Inherited}]/u', $text)) {
            return 'language';
        }
        if (preg_match(self::PRICE, $text) || self::looseNumber($text, $facts, $details)) {
            return 'price';
        }
        if (preg_match(self::BOOKING, $text)) {
            return 'booking';
        }
        preg_match_all('#(?:https?://|www\.)\S+|\b[a-z0-9-]+\.(?:com|in|net|org|co|io|me|ly|info|biz|online|shop|site|xyz)\b\S*#i', $text, $links);
        foreach ($links[0] as $link) {
            if (! str_contains(mb_strtolower($facts), mb_strtolower(rtrim($link, '.,)')))) {
                return 'link';
            }
        }

        return mb_strlen($text) > 1000 ? 'long' : null;
    }

    /** Digits from any script become 0-9, look-alike letters become plain ones, and invisible characters and the dot under Hindi letters go away. */
    private static function plain(string $s): string
    {
        $s = preg_replace('/\p{Cf}|\x{093C}/u', '', \Normalizer::normalize($s, \Normalizer::FORM_KC) ?: '') ?? '';
        $s = preg_replace_callback('/\p{Nd}/u', fn ($m) => (string) \IntlChar::charDigitValue($m[0]), $s) ?? '';

        return trim(str_replace(['’', '‘'], "'", $s));
    }

    /** A number of three digits or more that is not a date, a time, a known PIN code or the company's own phone number could be an amount. */
    private static function looseNumber(string $text, string $facts, array $details): bool
    {
        $months = 'jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sep(?:t|tember)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?';
        $year = '20(?:'.now()->format('y').'|'.now()->addYear()->format('y').'|'.now()->addYears(2)->format('y').')';
        $own = array_filter(array_map(fn ($n) => preg_replace('/\D/', '', $n), preg_match_all('/\+?\d[\d\s-]{8,}\d/', $facts, $m) ? $m[0] : []), fn ($n) => strlen($n) >= 10);
        $text = preg_replace_callback('/\+?\d[\d\s-]{8,}\d/', fn ($m) => in_array(preg_replace('/\D/', '', $m[0]), $own, true) ? ' ' : $m[0], $text);
        foreach (array_filter([$details['pickup_pincode'] ?? null, $details['drop_pincode'] ?? null]) as $pin) {
            $text = preg_replace('/\b'.preg_quote((string) $pin, '/').'\b/', ' ', $text);
        }
        // "Flat 1204" is fine when the customer gave that address. A bare 1204 is not.
        preg_match_all('/\d+/', ($details['pickup_address'] ?? '').' '.($details['drop_address'] ?? ''), $house);
        $text = preg_replace_callback('/\b(?:flat|house|plot|tower|block|sector|room|apartment|door|street|road|phase|unit|building|h\.?)\s*(?:no\.?|number)?\s*#?-?(\d{1,5})\b/i',
            fn ($m) => in_array($m[1], $house[0], true) ? ' ' : $m[0], $text);
        $text = preg_replace([
            '#\b\d{1,2}[/.-]\d{1,2}[/.-]'.$year.'\b#', "/\\b{$year}-\\d{2}-\\d{2}\\b/",
            "/\\b\\d{1,2}(?:st|nd|rd|th)?\\s+(?:{$months}),?(?:\\s+{$year})?\\b/i", "/\\b(?:{$months})\\s+\\d{1,2}(?:st|nd|rd|th)?,?(?:\\s+{$year})?\\b/i", "/\\b(?:{$months})\\s+{$year}\\b/i",
            '/\b\d{1,2}(?:[:.]\d{2})?\s*(?:am|pm)\b/i', '/\b\d{1,2}:\d{2}\b/',
        ], ' ', $text);

        return (bool) preg_match('/\d(?:[\s.,\'_]?\d){2,}|\d(?:-\d){2,}/', $text);
    }

    /** What the customer asks for that only a person may answer. Checked in code, so a customer cannot talk the agent out of it. */
    public static function needsPerson(string $message): ?string
    {
        $text = self::plain($message);

        return match (true) {
            (bool) preg_match('/\b(discount|concession|negotiat\w*|(kuch|thoda) kam|kam kar\w*|less (kar|please|price)|best (price|rate|offer)|chhoot|cheaper)\b|छूट|डिस्काउंट|कम कर/iu', $text) => 'discount',
            (bool) preg_match('/\b(price|prices|pricing|cost|costs|charges?|rate|rates|quote|quotation|estimate|how much|kitna|kitne|kitni|kharch\w*|kimat|keemat|budget|paisa|paise|rs|rupees?|fees?)\b|₹|कितन|कीमत|खर्च|दाम|रेट|कोटेशन|रुपय|पैस|चार्ज/iu', $text) => 'price',
            (bool) preg_match('/\b(complain\w*|damaged?|broken?|missing|stolen|lost|refund|cheat\w*|fraud|scam|police|court|consumer forum|worst|pathetic|very bad|late delivery|not (delivered|reached|received)|shikayat|toot\w*|tut gaya|chori|dhokha)\b|शिकायत|टूट|चोरी|धोखा|खराब/iu', $text) => 'complaint',
            (bool) preg_match('/\b((talk|speak|connect|chat) (to|with) (a |an |the |some |your )*(person|human|agent|someone|somebody|manager|owner|executive|staff|team|sir)|(real|actual) (person|human)|human|call me|call back|callback|phone karo|call karo|call kar\w*|baat kar\w*|manager|insaan)\b|बात कर|कॉल कर|मैनेजर|इंसान/iu', $text) => 'person',
            default => null,
        };
    }
}
