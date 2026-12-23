<?php

use App\Jobs\RunWhatsAppCampaign;
use App\Models\Connection;
use App\Models\WaCampaign;
use App\Services\WhatsAppCampaigns;
use App\Services\WhatsAppTemplates;
use App\Support\EveryCompany;
use Illuminate\Support\Facades\Schedule;

Schedule::call(fn () => EveryCompany::run(fn () => WaCampaign::where('status', 'running')->orWhere(fn ($q) => $q->where('status', 'scheduled')->where('scheduled_at', '<=', now()))
    ->pluck('id')->each(fn ($id) => RunWhatsAppCampaign::dispatch($id))))->everyMinute()->name('whatsapp-campaigns');
Schedule::call(fn () => EveryCompany::run(fn () => WhatsAppCampaigns::rescue()))->everyTenMinutes()->name('whatsapp-lost-messages');
// Meta can pause or change a template at any time.
Schedule::call(fn () => EveryCompany::run(fn () => ($c = Connection::for('whats-app')) && WhatsAppTemplates::sync($c)))->dailyAt('05:20')->name('whatsapp-templates');
