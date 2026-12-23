<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_chats', function (Blueprint $t) {
            // WhatsApp hides the number of people who use a username. Meta then sends only its own id for them.
            $t->string('phone', 20)->nullable()->change();
            $t->string('wa_user', 150)->nullable()->after('phone');
            $t->timestamp('marketing_stopped_at')->nullable()->after('opted_out_at');
            $t->unique(['company_id', 'wa_user']);
            $t->index(['company_id', 'lead_id']);
            $t->index(['company_id', 'assignee_id', 'last_message_at']);
        });
        Schema::table('wa_messages', function (Blueprint $t) {
            $t->integer('error_code')->nullable()->after('error');
            // What Meta says about the price: whether it charges for this message, and in which group.
            $t->boolean('billed')->nullable()->after('error_code');
            $t->string('price_group', 40)->nullable()->after('billed');
            $t->index(['company_id', 'created_at']);
            $t->index(['company_id', 'status', 'updated_at']);
        });
        Schema::create('wa_templates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('meta_id', 40)->nullable();
            $t->string('name', 190); // the name at Meta
            $t->string('alias', 60)->nullable(); // the name in Packo
            $t->string('language', 15);
            $t->string('category', 30);
            $t->string('status', 30);
            $t->string('reason', 300)->nullable();
            $t->string('format', 12)->default('POSITIONAL');
            $t->json('components');
            $t->json('map')->nullable(); // which lead field fills which variable
            $t->string('header_path')->nullable();
            $t->string('header_mime', 100)->nullable();
            $t->string('header_name', 190)->nullable();
            $t->string('header_media_id', 60)->nullable();
            $t->timestamp('header_media_at')->nullable();
            $t->timestamp('synced_at')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'name', 'language']);
            $t->unique(['company_id', 'alias']);
        });
        Schema::create('wa_replies', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('title', 60);
            $t->text('body');
            $t->timestamps();
            $t->unique(['company_id', 'title']);
        });
        Schema::create('wa_campaigns', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('template_id')->constrained('wa_templates');
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('name', 100);
            $t->string('status', 10)->default('draft'); // draft, scheduled, running, paused, done, stopped
            $t->json('filters');
            $t->unsignedSmallInteger('per_minute')->default(20);
            $t->json('rates')->nullable(); // prices on the day it started
            $t->string('note', 500)->nullable(); // why Packo paused it
            $t->timestamp('scheduled_at')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamp('last_batch_at')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'status', 'scheduled_at']);
        });
        Schema::create('wa_recipients', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('campaign_id')->constrained('wa_campaigns')->cascadeOnDelete();
            $t->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $t->foreignId('message_id')->nullable()->constrained('wa_messages')->nullOnDelete();
            $t->string('phone', 20)->nullable();
            $t->string('status', 10); // left_out, waiting, sent (see the message), failed (could not even be tried)
            $t->string('reason', 300)->nullable();
            $t->timestamps();
            $t->unique(['campaign_id', 'lead_id']);
            $t->index(['campaign_id', 'status', 'id']);
            $t->index(['company_id', 'phone', 'updated_at']);
        });
    }

    public function down(): void
    {
        foreach (['wa_recipients', 'wa_campaigns', 'wa_replies', 'wa_templates'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('wa_messages', function (Blueprint $t) {
            $t->index('company_id');
            $t->dropIndex(['company_id', 'created_at']);
            $t->dropIndex(['company_id', 'status', 'updated_at']);
            $t->dropColumn(['error_code', 'billed', 'price_group']);
        });
        Schema::table('wa_chats', function (Blueprint $t) {
            $t->dropUnique(['company_id', 'wa_user']);
            $t->dropIndex(['company_id', 'lead_id']);
            $t->dropIndex(['company_id', 'assignee_id', 'last_message_at']);
            $t->dropColumn(['wa_user', 'marketing_stopped_at']);
        });
    }
};
