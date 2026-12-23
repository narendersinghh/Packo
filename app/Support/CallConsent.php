<?php

namespace App\Support;

/**
 * What a person agrees to before the phone app reports calls. The version they agreed to is saved with the date.
 * Never change a text that is in use: add a new version, and put the same words in android/app/src/main/res/values/strings.xml.
 */
class CallConsent
{
    public const TEXTS = [
        1 => [
            'Packo Calls reads the call history of the work SIM you choose. It reads it on this phone.',
            'It sends Packo only the calls with people who are saved as leads: the time, the length, and whether you made, took or missed the call. It never records the sound of a call.',
            'Your other calls stay on this phone. To find out which numbers are leads, the app asks Packo in a coded form that Packo cannot read. Packo can see how many numbers were checked, but not which ones.',
            'Your managers can see the calls with leads in the call report.',
            'You can pause or unpair at any time. Only calls made after you agree are sent. Calls that were already sent stay in Packo.',
        ],
    ];

    public static function current(): int
    {
        return array_key_last(self::TEXTS);
    }
}
