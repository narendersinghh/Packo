<?php

namespace App\Support;

/** The AI could not answer. The message is plain and safe to show to staff. */
class AiProblem extends \RuntimeException
{
    /** @param string $kind off (not connected), limit (monthly limit reached), busy (try again later), refused, failed */
    public function __construct(public readonly string $kind, string $message)
    {
        parent::__construct($message);
    }
}
