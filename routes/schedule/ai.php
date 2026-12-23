<?php

use App\Jobs\AnswerChat;
use App\Models\AiCall;
use App\Models\AiTurn;
use App\Models\BotRun;
use App\Support\EveryCompany;
use Illuminate\Support\Facades\Schedule;

// Flows whose waiting time is over, and flows that a restart stopped halfway.
Schedule::call(fn () => EveryCompany::run(fn () => BotRun::whereNull('ended_at')
    ->where(fn ($q) => $q->where('resume_at', '<=', now())->orWhere(fn ($q) => $q->whereNull('resume_at')->where('updated_at', '<', now()->subMinutes(3))))
    ->limit(500)->pluck('chat_id')->each(fn ($id) => AnswerChat::dispatch($id))))->everyMinute()->name('continue-bot-flows')->withoutOverlapping(10);

Schedule::call(fn () => EveryCompany::run(function () {
    AiCall::where('created_at', '<', now()->subMonths(13))->limit(5000)->delete();
    AiTurn::where('created_at', '<', now()->subMonths(13))->limit(5000)->delete();
}))->dailyAt('03:55')->name('forget-old-ai-logs');
