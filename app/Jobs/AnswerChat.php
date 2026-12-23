<?php

namespace App\Jobs;

use App\Models\Company;
use App\Models\WaChat;
use App\Services\ChatAnswers;
use App\Services\Handover;
use App\Support\Tenant;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Answers one customer message, or continues a flow whose time has come when there is no message. Each chat is handled by one job at a time. */
class AnswerChat extends CompanyJob
{
    /** Waiting for another job on the same chat counts as a try, so errors are counted apart. */
    public int $tries = 25;

    public int $maxExceptions = 3;

    /** Shorter than the time after which the queue gives a job to someone else (90 seconds). */
    public int $timeout = 85;

    public function __construct(private int $chatId, private ?int $messageId = null)
    {
        parent::__construct();
    }

    protected function run(): void
    {
        $lock = self::lock($this->chatId);
        if (! $lock->get()) {
            $this->release(5);

            return;
        }
        try {
            ChatAnswers::handle($this->chatId, $this->messageId);
        } finally {
            $lock->release();
        }
    }

    public static function lock(int $chatId): \Illuminate\Contracts\Cache\Lock
    {
        return Cache::lock("chat-answer:{$chatId}", 95);
    }

    /** Nobody may be left waiting because of an error. */
    public function failed(?Throwable $e): void
    {
        $tenant = app(Tenant::class);
        $before = $tenant->id() ? $tenant->company() : null;
        $tenant->set(Company::find($this->companyId));
        if ($tenant->id() && ($chat = WaChat::find($this->chatId)) && $chat->mode !== 'person') {
            Handover::to($chat, 'error');
        }
        $tenant->set($before);
    }
}
