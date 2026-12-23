<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function table(string $name, callable $columns): void
    {
        Schema::create($name, function (Blueprint $t) use ($columns) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $columns($t);
            $t->timestamps();
        });
    }

    public function up(): void
    {
        // Every request to the AI service, with what it cost. No customer text is kept here.
        $this->table('ai_calls', function (Blueprint $t) {
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $t->string('feature', 20); // whatsapp, assistant, summary
            $t->string('model', 60);
            $t->string('status', 10)->default('running'); // running, done, failed
            $t->unsignedInteger('input_tokens')->default(0);
            $t->unsignedInteger('output_tokens')->default(0);
            $t->unsignedInteger('cache_read_tokens')->default(0);
            $t->unsignedInteger('cache_write_tokens')->default(0);
            // Millionths of a rupee, because one small request costs less than a paisa. While running it holds the most the request can cost.
            $t->unsignedBigInteger('cost_micros')->default(0);
            $t->string('error', 300)->nullable();
            $t->index(['company_id', 'created_at', 'cost_micros']);
        });

        // How the WhatsApp AI agent of one company behaves.
        $this->table('ai_agents', function (Blueprint $t) {
            $t->boolean('active')->default(false);
            $t->string('mode', 10)->default('suggest'); // suggest, auto
            $t->string('hours', 10)->default('always'); // always, open, closed
            $t->json('days')->nullable();
            $t->string('opens', 5)->default('09:30');
            $t->string('closes', 5)->default('19:00');
            $t->unsignedTinyInteger('max_replies')->default(12);
            $t->text('facts')->nullable();
            $t->string('handover_text', 300)->nullable();
            $t->unique('company_id');
        });
        // The agent's work in one chat, from its first answer until a person takes over.
        $this->table('ai_sessions', function (Blueprint $t) {
            $t->foreignId('chat_id')->constrained('wa_chats')->cascadeOnDelete();
            $t->unsignedBigInteger('from_message_id');
            $t->unsignedSmallInteger('replies')->default(0);
            $t->json('filled')->nullable(); // what the agent wrote on the lead, so it never changes what a person typed
            $t->string('ended_reason', 20)->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->unique('chat_id');
        });
        // One row for each customer message that the agent handled. This is its full log.
        $this->table('ai_turns', function (Blueprint $t) {
            $t->foreignId('chat_id')->constrained('wa_chats')->cascadeOnDelete();
            $t->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedBigInteger('message_id');
            $t->string('status', 12)->default('working'); // working, sending, sent, waiting, dismissed, replaced, handed, failed
            $t->text('reply')->nullable();
            $t->json('saved')->nullable();
            $t->string('reason', 20)->nullable();
            $t->string('note', 500)->nullable();
            $t->text('stopped_reply')->nullable(); // what the model wrote when a rule stopped it
            $t->unsignedBigInteger('sent_message_id')->nullable();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->unique('message_id'); // the same message is never answered twice
            $t->index(['company_id', 'status', 'id']);
            $t->index(['chat_id', 'status']);
        });

        $this->table('bots', function (Blueprint $t) {
            $t->string('name', 80);
            $t->string('starts', 10)->default('new_chat'); // new_chat, keyword
            $t->json('keywords')->nullable();
            $t->json('steps');
            $t->boolean('active')->default(false);
            $t->index(['company_id', 'active']);
        });
        $this->table('bot_runs', function (Blueprint $t) {
            $t->foreignId('bot_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('chat_id')->constrained('wa_chats')->cascadeOnDelete();
            // The chat again while the run is active. Being unique, it allows one active run for each chat.
            $t->unsignedBigInteger('active_chat')->nullable()->unique();
            $t->unsignedBigInteger('from_message_id')->unique();
            $t->unsignedBigInteger('last_message_id');
            $t->json('steps'); // as they were at the start, so editing a flow does not break chats in progress
            $t->json('state');
            $t->string('sending', 20)->nullable(); // set just before a message goes out; after a crash it is not sent again
            $t->json('filled')->nullable();
            $t->timestamp('resume_at')->nullable();
            $t->string('ended_reason', 20)->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->index(['company_id', 'ended_at', 'resume_at']);
            $t->index(['company_id', 'bot_id']);
        });

        $this->table('assistant_messages', function (Blueprint $t) {
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('role', 10); // user, assistant
            $t->text('body');
            $t->index(['company_id', 'user_id', 'id']);
        });
        // A change the assistant suggests. Nothing happens until the person presses its button.
        $this->table('assistant_actions', function (Blueprint $t) {
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('message_id')->nullable()->constrained('assistant_messages')->cascadeOnDelete();
            $t->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $t->string('type', 12); // note, task, follow_up, stage, whatsapp, email
            $t->json('data');
            $t->string('status', 10)->default('waiting'); // waiting, done, dismissed
            $t->index(['company_id', 'user_id', 'message_id']);
        });
        $this->table('lead_summaries', function (Blueprint $t) {
            $t->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->text('summary');
            $t->string('next_step', 300);
            $t->unique('lead_id');
        });
    }

    public function down(): void
    {
        foreach (['lead_summaries', 'assistant_actions', 'assistant_messages', 'bot_runs', 'bots', 'ai_turns', 'ai_sessions', 'ai_agents', 'ai_calls'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
