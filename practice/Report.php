<?php

namespace Practice;

use App\Models\Company;
use App\Models\WaMessage;
use App\Models\WaTemplate;
use App\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Some seconds after a message was sent, pretend WhatsApp says that it arrived and was read. */
class Report implements ShouldQueue
{
    use Queueable;

    public function __construct(private int $company, private string $id, private ?string $to, private string $status) {}

    public function handle(): void
    {
        app(Tenant::class)->set(Company::findOrFail($this->company));
        $m = WaMessage::where('wa_id', $this->id)->first();
        // Meta charges for templates once they are delivered, by the kind of template.
        $price = $m?->type === 'template' && $this->status !== 'sent' ? ['pricing' => ['type' => 'regular', 'category' => strtolower(WaTemplate::find($m->meta['template_id'])->category ?? 'utility')]] : [];
        Hook::whatsApp(['statuses' => [[...$price, 'id' => $this->id, 'status' => $this->status, 'timestamp' => (string) now()->timestamp, 'recipient_id' => $this->to]]]);
    }
}
