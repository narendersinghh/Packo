<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_templates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('name', 80);
            $t->string('subject', 200);
            $t->text('body');
            $t->timestamps();
            $t->unique(['company_id', 'name']);
        });
        Schema::create('emails', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // Set for payment reminders: the email is dropped when this invoice is paid before it leaves.
            $t->foreignId('invoice_id')->nullable()->constrained()->nullOnDelete();
            $t->string('once_key', 80)->nullable();
            $t->string('to');
            $t->string('subject', 200);
            $t->text('body');
            $t->json('files')->nullable();
            $t->string('status', 10)->default('queued'); // queued, sending, sent, failed, dropped
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->string('error', 500)->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'once_key']);
            $t->index(['company_id', 'lead_id', 'id']);
            $t->index(['company_id', 'status', 'updated_at']);
        });
        Schema::create('reminder_rules', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->smallInteger('days'); // below zero is before the due date
            $t->string('channel', 10); // whatsapp, email
            $t->string('template', 120)->nullable(); // the WhatsApp template
            $t->string('subject', 200)->nullable();
            $t->text('body')->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['company_id', 'days', 'channel']);
        });
        Schema::create('reminder_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $t->foreignId('lead_id')->constrained()->cascadeOnDelete();
            // The step itself, not the rule: deleting a rule and adding it again must not send twice.
            $t->smallInteger('days');
            $t->string('channel', 10);
            $t->unsignedBigInteger('balance_paise');
            $t->string('status', 10)->default('sending'); // sending, sent, failed
            $t->unsignedTinyInteger('attempts')->default(1);
            $t->string('error', 300)->nullable();
            $t->foreignId('email_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
            $t->unique(['company_id', 'invoice_id', 'days', 'channel']);
            $t->index(['company_id', 'id']);
        });
        Schema::table('leads', fn (Blueprint $t) => $t->boolean('no_reminders')->default(false));
    }

    public function down(): void
    {
        Schema::table('leads', fn (Blueprint $t) => $t->dropColumn('no_reminders'));
        foreach (['reminder_logs', 'reminder_rules', 'emails', 'email_templates'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
