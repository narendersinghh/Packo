<?php

namespace App\Services;

use App\Models\Lead;

/** Sends email to customers from the company's own mailbox. */
class Mailer
{
    public static function connected(): bool
    {
        return false;
    }

    /** Returns false, without an error, when email is not connected or the lead has no address. Files are [name => contents]. */
    public static function send(Lead $lead, string $subject, string $body, array $files = []): bool
    {
        return false;
    }
}
