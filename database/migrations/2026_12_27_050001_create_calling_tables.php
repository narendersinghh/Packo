<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('call_lists', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('name', 100);
            $t->text('note')->nullable(); // what to say or ask
            $t->json('filters');
            $t->date('due_on');
            $t->string('status', 10)->default('open'); // open, closed
            $t->timestamps();
            $t->index(['company_id', 'status', 'due_on']);
        });
        Schema::create('call_list_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('call_list_id')->constrained()->cascadeOnDelete();
            $t->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained();
            $t->unsignedInteger('position');
            $t->string('status', 10)->default('pending'); // pending, done, removed
            $t->string('result', 20)->nullable();
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('retry_at')->nullable();
            $t->timestamp('done_at')->nullable();
            $t->timestamps();
            $t->unique(['call_list_id', 'lead_id']);
            $t->index(['company_id', 'user_id', 'status', 'retry_at']);
            $t->index(['company_id', 'lead_id', 'status']);
        });
        // Who is calling a lead right now. One row for a lead, so two people never get the same one.
        Schema::create('call_holds', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('lead_id')->unique()->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('kind', 12)->nullable(); // why this lead came up
            $t->foreignId('item_id')->nullable()->constrained('call_list_items')->nullOnDelete();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('skip_until')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'user_id']);
        });

        Schema::create('call_devices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('name', 80);
            $t->char('token_hash', 64)->unique();
            $t->string('app_version', 20)->nullable();
            $t->unsignedSmallInteger('consent_version');
            $t->timestamp('consent_at')->nullable();
            $t->timestamp('counts_from')->nullable(); // calls before this are refused
            $t->timestamp('paused_at')->nullable();
            $t->timestamp('last_seen_at')->nullable();
            $t->timestamp('removed_at')->nullable();
            $t->foreignId('removed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['company_id', 'user_id', 'removed_at']);
        });
        Schema::create('call_pair_codes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $t->char('code_hash', 64)->unique();
            $t->timestamp('expires_at');
            $t->timestamps();
        });
        // The key that turns phone numbers into tags. See docs/CALL_TRACKER.md.
        Schema::create('call_keys', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->unique()->constrained()->cascadeOnDelete();
            $t->text('private_key');
            $t->text('modulus');
            $t->timestamps();
        });
        Schema::create('call_tags', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $t->char('phone_key', 10);
            $t->char('tag', 32);
            $t->timestamps();
            $t->unique(['lead_id', 'phone_key']);
            $t->index(['company_id', 'tag']);
            $t->index(['company_id', 'phone_key']);
        });

        Schema::table('calls', function (Blueprint $t) {
            $t->foreignId('device_id')->nullable()->after('source')->constrained('call_devices')->nullOnDelete();
            $t->char('client_id', 32)->nullable()->after('device_id'); // the phone's own id, so a repeat is not counted twice
            $t->timestamp('typed_at')->nullable()->after('client_id'); // when a person typed the result of a call the phone reported
            $t->foreignId('callback_task_id')->nullable()->after('typed_at')->constrained('tasks')->nullOnDelete();
            $t->unique(['device_id', 'client_id']);
        });
    }

    public function down(): void
    {
        Schema::table('calls', function (Blueprint $t) {
            $t->dropForeign(['device_id']);
            $t->dropForeign(['callback_task_id']);
            $t->dropUnique(['device_id', 'client_id']);
            $t->dropColumn(['device_id', 'client_id', 'typed_at', 'callback_task_id']);
        });
        foreach (['call_tags', 'call_keys', 'call_pair_codes', 'call_devices', 'call_holds', 'call_list_items', 'call_lists'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
