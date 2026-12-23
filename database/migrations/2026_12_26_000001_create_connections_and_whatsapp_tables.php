<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One outside service for one company, such as WhatsApp or IndiaMART. The keys are encrypted.
        Schema::create('connections', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('provider', 30);
            $t->text('config');
            $t->boolean('active')->default(false);
            // The secret part of the address that the service calls. The hash finds it; the encrypted copy shows it again.
            $t->char('hook_hash', 64)->unique();
            $t->text('hook_token');
            $t->timestamp('last_ok_at')->nullable();
            $t->timestamp('last_event_at')->nullable();
            $t->string('last_error', 500)->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'provider']);
        });
        // Everything a service sends is saved first and handled afterwards. The service's own id prevents doubles.
        Schema::create('hook_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('connection_id')->constrained()->cascadeOnDelete();
            $t->string('event_id', 190)->nullable();
            $t->longText('payload');
            $t->string('status', 10)->default('new'); // new, done, failed, ignored
            $t->string('error', 500)->nullable();
            $t->unsignedBigInteger('lead_id')->nullable();
            $t->timestamps();
            $t->unique(['connection_id', 'event_id']);
            $t->index(['company_id', 'status', 'created_at']);
        });
        Schema::create('wa_chats', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('phone', 20); // digits with country code, as WhatsApp sends it
            $t->string('name', 120)->nullable();
            $t->string('mode', 10)->default('person'); // who answers: person, bot, ai
            $t->json('bot_state')->nullable();
            $t->unsignedInteger('unread')->default(0);
            $t->string('last_text', 200)->nullable();
            $t->timestamp('last_in_at')->nullable(); // free replies are allowed for 24 hours after this
            $t->timestamp('last_message_at')->nullable();
            $t->timestamp('opted_out_at')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'phone']);
            $t->index(['company_id', 'last_message_at']);
        });
        Schema::create('wa_messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('chat_id')->constrained('wa_chats')->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('direction', 3); // in, out
            $t->string('sender', 12); // customer, person, bot, ai, campaign, automation, system
            $t->string('type', 15)->default('text'); // text, image, document, audio, video, template, button, location, other
            $t->text('body')->nullable();
            $t->string('template', 120)->nullable();
            $t->string('media_path')->nullable();
            $t->string('media_mime', 100)->nullable();
            $t->string('media_name', 190)->nullable();
            $t->string('wa_id', 190)->nullable();
            $t->string('status', 10)->default('queued'); // queued, sent, delivered, read, failed, received
            $t->string('error', 500)->nullable();
            $t->json('meta')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'wa_id']);
            $t->index(['chat_id', 'id']);
        });
    }

    public function down(): void
    {
        foreach (['wa_messages', 'wa_chats', 'hook_events', 'connections'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
