<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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
        // Private links for one job: "track" for the customer, "crew" for the driver or supervisor.
        $this->table('move_links', function (Blueprint $t) {
            $t->foreignId('move_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 10);
            $t->char('token_hash', 64)->unique();
            $t->string('person', 80)->nullable();
            $t->json('shares')->nullable(); // the kinds of documents the customer may open
            $t->boolean('active')->default(true);
            $t->timestamp('expires_at');
            $t->string('pin_hash')->nullable();
            $t->unsignedSmallInteger('pin_tries')->default(0);
            $t->timestamp('locked_until')->nullable();
            $t->timestamp('last_opened_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->index(['company_id', 'move_id', 'kind']);
        });
        $this->table('claims', function (Blueprint $t) {
            $t->foreignId('lead_id')->constrained();
            $t->foreignId('move_id')->constrained()->cascadeOnDelete();
            $t->string('number', 24);
            $t->string('source', 10); // crew, customer, staff
            $t->string('reported_by', 100)->nullable();
            $t->string('status', 10)->default('new'); // new, checking, approved, settled, rejected
            $t->json('items'); // [{name, problem, note, paise}]
            $t->text('details')->nullable();
            $t->unsignedBigInteger('claimed_paise')->default(0);
            $t->unsignedBigInteger('settled_paise')->default(0);
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note', 500)->nullable();
            $t->date('settled_on')->nullable();
            $t->string('settled_how', 120)->nullable();
            $t->string('client_key', 40)->nullable();
            $t->unique(['company_id', 'number']);
            $t->unique(['move_id', 'client_key']);
            $t->index(['company_id', 'status', 'id']);
            $t->index(['company_id', 'source', 'id']);
        });
        // What the receiver signed. Never changed afterwards, so it keeps its own copy of the package list.
        $this->table('delivery_proofs', function (Blueprint $t) {
            $t->foreignId('move_id')->unique()->constrained()->cascadeOnDelete();
            $t->string('receiver_name', 100);
            $t->string('relation', 20);
            $t->string('place', 200)->nullable();
            $t->text('remarks')->nullable();
            $t->json('packages')->nullable();
            $t->string('signature_path')->nullable(); // empty when signed on paper
            $t->timestamp('signed_at');
            $t->string('taken_by', 100)->nullable();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('ip', 45)->nullable();
            $t->string('client_key', 40)->nullable();
        });
        $this->table('job_photos', function (Blueprint $t) {
            $t->foreignId('move_id')->constrained()->cascadeOnDelete();
            $t->foreignId('claim_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('delivery_proof_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('stage', 10); // packing, loading, transit, delivery, damage, paper
            $t->string('source', 10);
            $t->string('note', 200)->nullable();
            $t->string('path');
            $t->unsignedInteger('size');
            $t->string('client_key', 40)->nullable();
            $t->unique(['move_id', 'client_key']);
            $t->index(['company_id', 'move_id', 'stage']);
        });
        // The value the customer declares. "fov" is the company's own charge for carrying the risk; "insurance" is a real policy.
        $this->table('risk_covers', function (Blueprint $t) {
            $t->foreignId('lead_id')->constrained();
            $t->foreignId('move_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 10);
            $t->string('status', 10)->default('waiting'); // waiting, accepted, declined, replaced
            $t->json('items'); // [{name, qty, paise}]
            $t->unsignedBigInteger('declared_paise');
            $t->decimal('percent', 5, 2);
            $t->unsignedBigInteger('charge_paise');
            $t->string('insurer', 120)->nullable();
            $t->string('policy_number', 60)->nullable();
            $t->date('policy_date')->nullable();
            $t->text('terms')->nullable();
            $t->string('decided_by', 100)->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->string('decided_how', 10)->nullable(); // link, paper
            $t->string('decided_ip', 45)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->index(['company_id', 'move_id', 'status']);
        });
        $this->table('stored_goods', function (Blueprint $t) {
            $t->foreignId('lead_id')->constrained();
            $t->foreignId('move_id')->constrained()->cascadeOnDelete();
            $t->string('location', 120);
            $t->unsignedInteger('packages');
            $t->unsignedInteger('packages_left');
            $t->string('status', 10)->default('active'); // active, ended
            $t->date('started_on');
            $t->date('ends_on')->nullable();
            $t->date('ended_on')->nullable();
            $t->unsignedBigInteger('monthly_paise');
            $t->date('first_bill_on');
            $t->unsignedSmallInteger('months_billed')->default(0);
            $t->date('next_bill_on')->nullable();
            $t->string('notes', 1000)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->index(['company_id', 'status', 'next_bill_on']);
            $t->index(['company_id', 'status', 'ends_on']);
        });
        $this->table('storage_releases', function (Blueprint $t) {
            $t->foreignId('stored_goods_id')->constrained('stored_goods')->cascadeOnDelete();
            $t->unsignedInteger('packages');
            $t->date('released_on');
            $t->string('released_to', 120);
            $t->string('note', 300)->nullable();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
        });
        // One row for each month that was billed. The unique key is what stops a second invoice for the same month.
        $this->table('storage_bills', function (Blueprint $t) {
            $t->foreignId('stored_goods_id')->constrained('stored_goods')->cascadeOnDelete();
            $t->foreignId('invoice_id')->nullable()->constrained()->nullOnDelete();
            $t->date('period_from');
            $t->date('period_to');
            $t->unsignedBigInteger('amount_paise');
            $t->unique(['stored_goods_id', 'period_from']);
        });
        $this->table('feedbacks', function (Blueprint $t) {
            $t->foreignId('lead_id')->constrained();
            $t->foreignId('move_id')->unique()->constrained()->cascadeOnDelete();
            $t->unsignedTinyInteger('rating');
            $t->text('comment')->nullable();
            $t->string('ip', 45)->nullable();
            $t->index(['company_id', 'rating', 'id']);
        });
        Schema::table('moves', fn (Blueprint $t) => $t->timestamp('delivered_told_at')->nullable());
        // Jobs delivered before today must not start automations when someone closes them.
        DB::table('moves')->whereNotNull('delivered_at')->update(['delivered_told_at' => DB::raw('delivered_at')]);
    }

    public function down(): void
    {
        Schema::table('moves', fn (Blueprint $t) => $t->dropColumn('delivered_told_at'));
        foreach (['feedbacks', 'storage_bills', 'storage_releases', 'stored_goods', 'risk_covers', 'job_photos', 'delivery_proofs', 'claims', 'move_links'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
