<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Money is whole paise. Every business table carries company_id. */
    private function table(string $name, callable $columns, bool $softDeletes = false): void
    {
        Schema::create($name, function (Blueprint $t) use ($columns, $softDeletes) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $columns($t);
            $t->timestamps();
            if ($softDeletes) {
                $t->softDeletes();
            }
        });
    }

    private function totals(Blueprint $t): void
    {
        foreach (['subtotal', 'discount', 'taxable', 'cgst', 'sgst', 'igst'] as $c) {
            $t->unsignedBigInteger($c.'_paise')->default(0);
        }
        $t->smallInteger('round_off_paise')->default(0);
        $t->unsignedBigInteger('total_paise')->default(0);
    }

    private function customer(Blueprint $t): void
    {
        $t->string('customer_name');
        $t->string('customer_phone', 20)->nullable();
        $t->string('customer_email')->nullable();
        $t->text('customer_address')->nullable();
        $t->string('customer_gstin', 15)->nullable();
        $t->char('place_of_supply', 2);
    }

    public function up(): void
    {
        $this->table('stages', function (Blueprint $t) {
            $t->string('name', 60);
            $t->string('color', 7)->default('#64748b');
            $t->string('kind', 10)->default('open'); // open, booked, won, lost
            $t->boolean('is_initial')->default(false);
            $t->unsignedSmallInteger('position')->default(0);
        });
        $this->table('sources', function (Blueprint $t) {
            $t->string('name', 60);
            $t->unique(['company_id', 'name']);
        });
        $this->table('lost_reasons', function (Blueprint $t) {
            $t->string('name', 80);
            $t->unique(['company_id', 'name']);
        });
        $this->table('custom_fields', function (Blueprint $t) {
            $t->string('label', 60);
            $t->string('type', 12);
            $t->json('options')->nullable();
            $t->boolean('required')->default(false);
            $t->boolean('active')->default(true);
            $t->unsignedSmallInteger('position')->default(0);
        });
        $this->table('number_sequences', function (Blueprint $t) {
            $t->string('kind', 20);
            $t->string('period', 8);
            $t->unsignedInteger('last')->default(0);
            $t->unique(['company_id', 'kind', 'period']);
        });
        $this->table('tax_rules', function (Blueprint $t) {
            $t->string('name', 100);
            $t->string('sac', 8)->nullable();
            $t->decimal('rate', 5, 2)->default(0);
            $t->string('mode', 10)->default('forward'); // forward, reverse, exempt
            $t->string('note', 300)->nullable();
            $t->date('effective_from');
            $t->date('effective_to')->nullable();
            $t->boolean('confirmed')->default(false);
        });
        $this->table('library_items', function (Blueprint $t) {
            $t->string('room', 40);
            $t->string('name', 80);
            $t->decimal('cft', 8, 2)->default(0);
        });

        $this->table('leads', function (Blueprint $t) {
            $t->unsignedInteger('number');
            $t->string('name', 120);
            $t->string('phone', 20);
            $t->char('phone_key', 10);
            $t->string('alt_phone', 20)->nullable();
            $t->string('email')->nullable();
            $t->string('company_name', 120)->nullable();
            $t->foreignId('stage_id')->constrained();
            $t->foreignId('source_id')->nullable()->constrained();
            $t->foreignId('owner_id')->nullable()->constrained('users');
            $t->foreignId('lost_reason_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedTinyInteger('rating')->default(0);
            $t->unsignedBigInteger('value_paise')->default(0);
            $t->json('tags')->nullable();
            $t->boolean('do_not_call')->default(false);
            $t->string('move_type', 20)->default('home');
            $t->string('home_size', 30)->nullable();
            $t->date('move_date')->nullable();
            $t->date('move_date_to')->nullable();
            foreach (['pickup', 'drop'] as $end) {
                $t->string($end.'_address', 300)->nullable();
                $t->string($end.'_city', 80)->nullable();
                $t->char($end.'_state', 2)->nullable();
                $t->char($end.'_pincode', 6)->nullable();
                $t->tinyInteger($end.'_floor')->nullable();
                $t->boolean($end.'_lift')->nullable();
                $t->boolean($end.'_truck_access')->nullable();
            }
            $t->text('requirements')->nullable();
            $t->json('custom')->nullable();
            $t->timestamp('next_follow_up_at')->nullable();
            $t->timestamp('booked_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->unique(['company_id', 'number']);
            $t->index(['company_id', 'phone_key']);
            $t->index(['company_id', 'stage_id', 'created_at']);
            $t->index(['company_id', 'owner_id', 'created_at']);
            $t->index(['company_id', 'created_at']);
            $t->index(['company_id', 'next_follow_up_at']);
            $t->index(['company_id', 'booked_at']);
            // Holds everything the stage counts and values need, so they never read whole leads.
            $t->index(['company_id', 'deleted_at', 'stage_id', 'owner_id', 'value_paise', 'closed_at', 'booked_at'], 'leads_totals_index');
        }, softDeletes: true);
        $this->table('lead_stage_changes', function (Blueprint $t) {
            $t->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $t->foreignId('from_stage_id')->nullable()->constrained('stages')->nullOnDelete();
            $t->foreignId('to_stage_id')->nullable()->constrained('stages')->nullOnDelete();
            $t->foreignId('user_id')->nullable()->constrained();
            $t->index(['lead_id', 'created_at']);
        });
        $this->table('activities', function (Blueprint $t) {
            $t->foreignId('lead_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained();
            $t->string('type', 20);
            $t->text('body');
            $t->index(['lead_id', 'created_at']);
            $t->index(['company_id', 'created_at']);
        });
        $this->table('tasks', function (Blueprint $t) {
            $t->foreignId('lead_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('assignee_id')->constrained('users');
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->string('title', 160);
            $t->string('type', 40)->default('Follow up');
            $t->string('priority', 10)->default('medium');
            $t->string('status', 10)->default('pending');
            $t->text('notes')->nullable();
            $t->timestamp('due_at');
            $t->timestamp('completed_at')->nullable();
            $t->index(['company_id', 'assignee_id', 'status', 'due_at']);
            $t->index(['company_id', 'status', 'due_at']);
        });
        $this->table('events', function (Blueprint $t) {
            $t->foreignId('lead_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained();
            $t->string('title', 160);
            $t->timestamp('starts_at');
            $t->timestamp('ends_at');
            $t->text('notes')->nullable();
            $t->index(['company_id', 'starts_at']);
        });
        $this->table('calls', function (Blueprint $t) {
            $t->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained();
            $t->string('phone', 20);
            $t->string('direction', 10)->default('outgoing');
            $t->string('outcome', 20);
            $t->string('result', 20)->nullable();
            $t->unsignedInteger('duration_sec')->default(0);
            $t->string('source', 10)->default('manual');
            $t->text('notes')->nullable();
            $t->timestamp('started_at');
            $t->index(['company_id', 'started_at']);
            $t->index(['lead_id', 'outcome', 'started_at']);
            $t->index(['company_id', 'user_id', 'started_at']);
        });
        $this->table('attachments', function (Blueprint $t) {
            $t->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained();
            $t->string('category', 20)->default('photo');
            $t->string('name');
            $t->string('path');
            $t->string('mime', 80);
            $t->unsignedBigInteger('size');
        });

        $this->table('surveys', function (Blueprint $t) {
            $t->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $t->foreignId('surveyor_id')->nullable()->constrained('users');
            $t->string('mode', 10)->default('visit'); // visit, video, photos
            $t->string('status', 10)->default('scheduled'); // scheduled, done, cancelled
            $t->timestamp('scheduled_at')->nullable();
            $t->decimal('total_cft', 10, 2)->default(0);
            $t->text('notes')->nullable();
            $t->index(['company_id', 'scheduled_at']);
        });
        $this->table('survey_items', function (Blueprint $t) {
            $t->foreignId('survey_id')->constrained()->cascadeOnDelete();
            $t->string('room', 40);
            $t->string('name', 80);
            $t->unsignedSmallInteger('qty')->default(1);
            $t->decimal('cft', 8, 2)->default(0);
            $t->boolean('fragile')->default(false);
            $t->boolean('dismantle')->default(false);
            $t->unsignedBigInteger('declared_value_paise')->default(0);
            $t->string('remarks', 200)->nullable();
        });

        $this->table('quotations', function (Blueprint $t) {
            $t->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $t->foreignId('survey_id')->nullable()->constrained()->nullOnDelete();
            $t->string('number', 24);
            $t->unsignedSmallInteger('version')->default(1);
            $t->string('status', 12)->default('draft'); // draft, sent, accepted, rejected, superseded
            $t->date('issue_date');
            $t->date('valid_until');
            $this->customer($t);
            $t->string('moving_from', 400)->nullable();
            $t->string('moving_to', 400)->nullable();
            $t->date('move_date')->nullable();
            $t->decimal('total_cft', 10, 2)->default(0);
            $this->totals($t);
            $t->unsignedBigInteger('advance_paise')->default(0);
            $t->text('terms')->nullable();
            $t->text('notes')->nullable();
            $t->char('token_hash', 64)->nullable()->unique();
            $t->timestamp('sent_at')->nullable();
            $t->timestamp('viewed_at')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->string('decided_by', 120)->nullable();
            $t->string('decided_ip', 45)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->unique(['company_id', 'number', 'version']);
            $t->index(['company_id', 'status', 'created_at']);
        });
        // "moves" is what the screens call a job; Laravel's queue already owns the "jobs" table.
        $this->table('moves', function (Blueprint $t) {
            $t->foreignId('lead_id')->constrained();
            $t->foreignId('quotation_id')->nullable()->unique()->constrained();
            $t->string('number', 24);
            $t->string('status', 12)->default('booked');
            $t->date('packing_date')->nullable();
            $t->date('loading_date')->nullable();
            $t->date('delivery_date')->nullable();
            $t->string('vehicle_number', 15)->nullable();
            $t->string('driver_name', 80)->nullable();
            $t->string('driver_phone', 20)->nullable();
            $t->string('crew', 300)->nullable();
            $t->text('instructions')->nullable();
            $t->timestamp('delivered_at')->nullable();
            $t->unique(['company_id', 'number']);
            $t->index(['company_id', 'status', 'loading_date']);
        });
        $this->table('lrs', function (Blueprint $t) {
            $t->foreignId('move_id')->constrained()->cascadeOnDelete();
            $t->string('number', 24);
            $t->date('issue_date');
            foreach (['consignor', 'consignee'] as $party) {
                $t->string($party.'_name', 120);
                $t->string($party.'_phone', 20)->nullable();
                $t->string($party.'_address', 400)->nullable();
                $t->string($party.'_gstin', 15)->nullable();
            }
            $t->string('origin', 120);
            $t->string('destination', 120);
            $t->string('vehicle_number', 15);
            $t->string('driver_name', 80)->nullable();
            $t->string('driver_phone', 20)->nullable();
            $t->unsignedInteger('packages');
            $t->string('goods_description', 400);
            $t->decimal('gross_weight_kg', 10, 2);
            $t->string('freight_terms', 12)->default('paid'); // paid, to_pay, billed
            $t->unsignedBigInteger('freight_paise')->default(0);
            $t->unsignedBigInteger('declared_value_paise')->default(0);
            $t->string('risk', 10)->default('owner'); // owner, carrier
            $t->string('tax_payable_by', 12)->default('transporter'); // consignor, consignee, transporter, exempt
            $t->string('tax_payer_gstin', 15)->nullable();
            $t->string('invoice_number', 40)->nullable();
            $t->string('eway_bill', 20)->nullable();
            $t->string('demurrage', 200)->nullable();
            $t->string('remarks', 400)->nullable();
            $t->unique(['company_id', 'number']);
        });
        $this->table('packing_items', function (Blueprint $t) {
            $t->foreignId('move_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('position');
            $t->string('contents', 200);
            $t->unsignedSmallInteger('qty')->default(1);
            $t->string('material', 80)->nullable();
            $t->string('condition', 120)->nullable();
            $t->boolean('loaded')->default(false);
            $t->boolean('delivered')->default(false);
            $t->index(['move_id', 'position']);
        });

        $this->table('invoices', function (Blueprint $t) {
            $t->foreignId('lead_id')->constrained();
            $t->foreignId('move_id')->nullable()->constrained();
            $t->foreignId('quotation_id')->nullable()->constrained();
            $t->foreignId('original_invoice_id')->nullable()->constrained('invoices');
            $t->string('type', 12)->default('invoice'); // invoice, credit_note
            $t->string('number', 24)->nullable();
            $t->string('status', 10)->default('draft'); // draft, issued
            $t->date('issue_date');
            $t->date('due_date')->nullable();
            $this->customer($t);
            $this->totals($t);
            $t->bigInteger('balance_paise')->default(0);
            $t->text('terms')->nullable();
            $t->string('reason', 200)->nullable();
            $t->timestamp('issued_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->unique(['company_id', 'number']);
            $t->index(['company_id', 'type', 'status', 'issue_date']);
            $t->index(['company_id', 'status', 'due_date']);
        });
        $this->table('document_lines', function (Blueprint $t) {
            $t->string('document_type', 12);
            $t->unsignedBigInteger('document_id');
            $t->unsignedSmallInteger('position');
            $t->string('description', 300);
            $t->foreignId('tax_rule_id')->nullable()->constrained()->nullOnDelete();
            $t->string('sac', 8)->nullable();
            $t->decimal('qty', 10, 2)->default(1);
            $t->string('unit', 20)->nullable();
            $t->unsignedBigInteger('rate_paise');
            $t->unsignedBigInteger('amount_paise');
            $t->unsignedBigInteger('taxable_paise');
            $t->string('tax_mode', 10)->default('forward');
            $t->decimal('tax_rate', 5, 2)->default(0);
            $t->string('tax_note', 300)->nullable();
            $t->index(['document_type', 'document_id', 'position']);
        });
        $this->table('payments', function (Blueprint $t) {
            $t->foreignId('lead_id')->constrained();
            $t->foreignId('move_id')->nullable()->constrained();
            $t->string('kind', 10)->default('receipt'); // receipt, refund
            $t->string('number', 24);
            $t->unsignedBigInteger('amount_paise');
            $t->string('mode', 10);
            $t->string('reference', 80)->nullable();
            $t->date('received_on');
            $t->string('notes', 300)->nullable();
            $t->foreignId('recorded_by')->nullable()->constrained('users');
            $t->timestamp('voided_at')->nullable();
            $t->foreignId('voided_by')->nullable()->constrained('users');
            $t->string('void_reason', 200)->nullable();
            $t->unique(['company_id', 'number']);
            $t->index(['company_id', 'received_on']);
        });
        $this->table('payment_allocations', function (Blueprint $t) {
            $t->foreignId('payment_id')->constrained()->cascadeOnDelete();
            $t->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('amount_paise');
        });

        $this->table('saved_views', function (Blueprint $t) {
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('name', 60);
            $t->json('filters');
        });
        $this->table('audit_logs', function (Blueprint $t) {
            $t->foreignId('user_id')->nullable()->constrained();
            $t->string('action', 40);
            $t->string('subject_type', 40)->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('summary', 300)->nullable();
            $t->json('changes')->nullable();
            $t->string('ip', 45)->nullable();
            $t->index(['company_id', 'created_at']);
            $t->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        foreach (['audit_logs', 'saved_views', 'payment_allocations', 'payments', 'document_lines', 'invoices', 'packing_items', 'lrs', 'moves',
            'quotations', 'survey_items', 'surveys', 'attachments', 'calls', 'events', 'tasks', 'activities', 'lead_stage_changes', 'leads',
            'library_items', 'tax_rules', 'number_sequences', 'custom_fields', 'lost_reasons', 'sources', 'stages'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
