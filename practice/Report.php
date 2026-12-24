<?php

namespace Practice;

use App\Models\Company;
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
        Hook::whatsApp(['statuses' => [['id' => $this->id, 'status' => $this->status, 'timestamp' => (string) now()->timestamp, 'recipient_id' => $this->to]]]);
    }
}
