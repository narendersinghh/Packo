<?php

namespace App\Services;

use Illuminate\Support\Carbon;

/** Writes a calendar file (RFC 5545). Times are given in UTC, which every calendar shows in the reader's own time zone. */
class Ics
{
    private array $lines;

    public function __construct(string $name)
    {
        $this->lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Packo//Calendar//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH', 'X-WR-CALNAME:'.self::text($name), 'REFRESH-INTERVAL;VALUE=DURATION:PT1H', 'X-PUBLISHED-TTL:PT1H'];
    }

    public function add(string $uid, string $title, Carbon $start, ?Carbon $end, Carbon $changed, string $url, ?string $place = null, bool $allDay = false): void
    {
        $time = fn (Carbon $t) => $t->copy()->utc()->format('Ymd\THis\Z');
        $this->lines = [...$this->lines, 'BEGIN:VEVENT', "UID:{$uid}", 'DTSTAMP:'.$time($changed), 'LAST-MODIFIED:'.$time($changed),
            // A whole day has no time zone. Its end is the day after.
            ...($allDay ? ['DTSTART;VALUE=DATE:'.$start->format('Ymd'), 'DTEND;VALUE=DATE:'.($end ?? $start)->copy()->addDay()->format('Ymd'), 'TRANSP:TRANSPARENT']
                : ['DTSTART:'.$time($start), 'DTEND:'.$time($end && $end->gt($start) ? $end : $start->copy()->addMinutes(30))]),
            'SUMMARY:'.self::text($title), ...($place ? ['LOCATION:'.self::text($place)] : []), "URL:{$url}", 'END:VEVENT'];
    }

    public function __toString(): string
    {
        return implode('', array_map(fn ($l) => self::fold($l)."\r\n", [...$this->lines, 'END:VCALENDAR']));
    }

    private static function text(string $s): string
    {
        $s = preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', '', str_replace(["\r\n", "\r"], "\n", mb_scrub($s)));

        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $s);
    }

    /** At most 75 bytes on a line, without cutting a letter in half. */
    private static function fold(string $line): string
    {
        $out = '';
        $room = 75;
        while (strlen($line) > $room) {
            $part = mb_strcut($line, 0, $room, 'UTF-8');
            $out .= $part."\r\n ";
            $line = substr($line, strlen($part));
            $room = 74; // the space at the start counts
        }

        return $out.$line;
    }
}
