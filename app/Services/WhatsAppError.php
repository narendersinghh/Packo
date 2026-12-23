<?php

namespace App\Services;

/** Meta refused a request, or did not answer. The message is written for the person who reads it on screen. */
class WhatsAppError extends \RuntimeException
{
    /**
     * @param  bool  $again  trying later can help
     * @param  bool  $unsure  no clear answer came, so the message may or may not have been sent
     */
    public function __construct(string $message, public ?int $metaCode = null, public bool $again = false, public bool $unsure = false)
    {
        parent::__construct($message);
    }
}
