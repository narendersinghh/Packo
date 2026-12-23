<?php

namespace App\Support;

use Illuminate\Database\UniqueConstraintViolationException;

/** Saves money and stock once when a button is pressed twice or the phone sends the form again. */
class Once
{
    public const RULE = 'nullable|string|max:44|regex:/^[\w-]+$/';

    /** Runs the work. When the same form was already saved, nothing happens and the answer is null. */
    public static function run(callable $work): mixed
    {
        try {
            return $work();
        } catch (UniqueConstraintViolationException $e) {
            if (str_contains($e->getMessage(), 'request_key')) {
                return null;
            }
            throw $e;
        }
    }
}
