<?php

namespace App\Jobs;

use App\Models\Connection;
use App\Models\HookEvent;
use Throwable;

class HandleHookEvent extends CompanyJob
{
    public function __construct(private int $eventId)
    {
        parent::__construct();
    }

    protected function run(): void
    {
        $event = HookEvent::find($this->eventId);
        if (! $event || $event->status === 'done') {
            return;
        }
        $connection = Connection::findOrFail($event->connection_id);
        try {
            $lead = $connection->provider()->handle($event, $connection);
            $event->update(['status' => 'done', 'error' => null, 'lead_id' => $lead]);
        } catch (Throwable $e) {
            $event->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);
            throw $e;
        }
    }
}
