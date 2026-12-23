<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every enquiry that arrived by itself, also the ones that could not become a lead.
        Schema::create('captured_leads', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('via', 30); // website-form, meta-leads, google-ads, india-mart, just-dial, google-sheets
            $t->string('external_id', 190)->nullable(); // the service's own id, so nothing is added twice
            $t->foreignId('hook_event_id')->nullable()->constrained()->nullOnDelete();
            $t->string('result', 10)->default('waiting'); // waiting, added, joined, reopened, invalid, failed, spam, test
            $t->string('error', 500)->nullable();
            $t->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            // Filled only on the enquiry that made the lead. Reports read campaign and ad from it, so there can be only one.
            $t->foreignId('origin_lead_id')->nullable()->unique()->constrained('leads')->nullOnDelete();
            $t->foreignId('source_id')->nullable()->constrained()->nullOnDelete();
            $t->string('name', 190)->nullable();
            $t->string('phone', 60)->nullable();
            foreach (['campaign', 'ad', 'form'] as $c) {
                $t->string($c, 190)->nullable();
                $t->string($c.'_id', 60)->nullable();
            }
            $t->string('landing_page', 500)->nullable();
            $t->longText('data'); // encrypted: everything the customer sent
            $t->timestamps();
            $t->unique(['company_id', 'via', 'external_id']);
            $t->index(['company_id', 'created_at']);
            $t->index(['company_id', 'result', 'created_at']);
            $t->index(['company_id', 'via', 'created_at']);
            $t->index(['company_id', 'campaign_id']);
            $t->index(['company_id', 'ad_id']);
        });
        Schema::create('web_forms', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->char('token', 24)->unique();
            $t->string('name', 80);
            $t->boolean('active')->default(true);
            $t->string('title', 120);
            $t->string('intro', 500)->nullable();
            $t->string('button', 40);
            $t->string('thanks', 500);
            $t->string('consent', 300)->nullable();
            $t->json('fields');
            $t->timestamps();
        });

        Schema::create('automations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('name', 100);
            $t->string('trigger', 30);
            $t->json('settings')->nullable(); // of the trigger, such as which stage or how many days
            $t->json('conditions');
            $t->json('steps');
            $t->json('stops');
            $t->boolean('repeats')->default(false); // false: once for each lead
            $t->boolean('active')->default(false);
            // Only things that happen after this start it, so switching it on never writes to every old lead.
            $t->timestamp('activated_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['company_id', 'active', 'trigger']);
        });
        Schema::create('automation_runs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('automation_id')->constrained()->cascadeOnDelete();
            $t->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $t->string('run_key', 100); // the same happening never starts the same automation twice
            $t->string('status', 10)->default('waiting'); // waiting, running, done, stopped
            $t->string('note', 300)->nullable();
            $t->unsignedSmallInteger('position')->default(0);
            $t->json('steps'); // as they were when the run started
            $t->json('stops');
            $t->json('state');
            $t->timestamp('next_at')->nullable();
            $t->timestamps();
            $t->unique(['automation_id', 'run_key']);
            $t->index(['company_id', 'status', 'next_at']);
            $t->index(['company_id', 'created_at']);
            $t->index(['automation_id', 'lead_id', 'created_at']);
        });
        Schema::create('automation_run_steps', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('automation_run_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('position');
            $t->string('result', 10); // started, done, skipped, failed
            $t->string('detail', 500)->nullable();
            $t->timestamps();
            $t->unique(['automation_run_id', 'position']); // each step can begin only once
        });
    }

    public function down(): void
    {
        foreach (['automation_run_steps', 'automation_runs', 'automations', 'web_forms', 'captured_leads'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
