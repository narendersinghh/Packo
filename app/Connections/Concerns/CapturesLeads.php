<?php

namespace App\Connections\Concerns;

use App\Models\Connection;
use App\Models\HookEvent;
use App\Models\Source;
use App\Services\LeadCapture;
use Throwable;

/** Shared by every connection that brings in leads. The class says how to read an event; the rest is the same for all. */
trait CapturesLeads
{
    /** Lead details from one event, as LeadCapture::take() wants them. */
    abstract protected function read(array $payload, Connection $c): array;

    public function group(): string
    {
        return 'Leads';
    }

    public function handle(HookEvent $event, Connection $c): ?int
    {
        try {
            $enquiry = $this->read($event->payload, $c);
        } catch (Throwable $e) {
            LeadCapture::failed(self::key(), $event->event_id, $event->id, $e instanceof \RuntimeException && ! $e instanceof \Illuminate\Http\Client\HttpClientException && ! $e instanceof \PDOException ? $e->getMessage() : $this->label().' did not answer. Packo tries again by itself.', ['answers' => array_filter($event->payload, is_scalar(...))]);
            throw $e;
        }
        $row = LeadCapture::take(self::key(), ['external_id' => $event->event_id, 'source' => $this->sourceName(), 'source_id' => $c->get('source_id'), ...$enquiry], $event->id);

        return $row->lead_id;
    }

    protected function sourceName(): string
    {
        return $this->label();
    }

    protected function sourceField(): array
    {
        return ['source_id' => ['label' => 'Lead source', 'options' => Source::orderBy('name')->pluck('name', 'id')->all(), 'hint' => 'Leave empty to use "'.$this->sourceName().'".']];
    }

    /** Services that do not sign their calls are known only by the long secret address. */
    protected function secretAddress(): string
    {
        return 'Anyone who has the address can send enquiries to it, so give it only to '.$this->label().'.';
    }
}
