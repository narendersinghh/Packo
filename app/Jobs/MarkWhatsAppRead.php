<?php

namespace App\Jobs;

use App\Models\Connection;
use App\Models\WaMessage;
use App\Services\WhatsAppApi;
use App\Services\WhatsAppError;

/** Shows the customer two blue ticks once someone in the team has opened the chat. */
class MarkWhatsAppRead extends CompanyJob
{
    public int $tries = 1;

    public function __construct(private int $chatId)
    {
        parent::__construct();
    }

    protected function run(): void
    {
        $c = Connection::for('whats-app');
        $id = WaMessage::where(['chat_id' => $this->chatId, 'direction' => 'in'])->where('created_at', '>', now()->subDays(29))->latest('id')->value('wa_id');
        if ($c && $id) {
            try {
                WhatsAppApi::post($c, $c->get('phone_id').'/messages', ['messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => $id]);
            } catch (WhatsAppError) {
                // Ticks are a courtesy. The chat itself is not affected.
            }
        }
    }
}
