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

    /** The form sends the same key when a button is pressed twice, so money and stock are saved once. */
    private function once(Blueprint $t): void
    {
        $t->string('request_key', 50)->nullable();
        $t->unique(['company_id', 'request_key']);
    }

    private function cancelled(Blueprint $t): void
    {
        $t->timestamp('voided_at')->nullable();
        $t->foreignId('voided_by')->nullable()->constrained('users');
        $t->string('void_reason', 200)->nullable();
    }

    private function file(Blueprint $t): void
    {
        $t->string('file_name', 200)->nullable();
        $t->string('path')->nullable();
        $t->string('mime', 80)->nullable();
    }

    public function up(): void
    {
        $this->table('vendors', function (Blueprint $t) {
            $t->string('name', 120);
            $t->string('kind', 12); // transporter, packing, labour, other
            $t->string('contact_name', 120)->nullable();
            $t->string('phone', 20)->nullable();
            $t->string('email')->nullable();
            $t->string('address', 400)->nullable();
            $t->string('gstin', 15)->nullable();
            $t->text('bank_details')->nullable(); // encrypted
            $t->string('notes', 1000)->nullable();
            $t->boolean('active')->default(true);
            $t->unique(['company_id', 'name']);
            $t->index(['company_id', 'active', 'kind', 'name']);
        });
        $this->table('vehicles', function (Blueprint $t) {
            $t->string('number', 15);
            $t->string('ownership', 6)->default('own'); // own, hired
            $t->foreignId('vendor_id')->nullable()->constrained();
            $t->string('type', 40);
            $t->decimal('capacity_cft', 8, 2)->nullable();
            $t->unsignedInteger('capacity_kg')->nullable();
            $t->string('notes', 1000)->nullable();
            $t->boolean('active')->default(true);
            $t->unique(['company_id', 'number']);
            $t->index(['company_id', 'active', 'ownership', 'number']);
        });
        $this->table('vehicle_documents', function (Blueprint $t) {
            $t->foreignId('vehicle_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 10); // rc, insurance, fitness, permit, puc
            $t->string('number', 60)->nullable();
            $t->date('expires_on')->nullable();
            $this->file($t);
            $t->string('reminded', 20)->nullable(); // the expiry date and step already reminded about
            $t->unique(['vehicle_id', 'kind']);
            $t->index(['company_id', 'expires_on']);
        });
        $this->table('workers', function (Blueprint $t) {
            $t->string('name', 80);
            $t->string('role', 12); // driver, packer, loader, supervisor
            $t->string('phone', 20)->nullable();
            $t->string('licence_number', 30)->nullable();
            $t->date('licence_expires_on')->nullable();
            $t->string('licence_reminded', 20)->nullable();
            $t->unsignedBigInteger('day_rate_paise')->default(0);
            $t->string('notes', 1000)->nullable();
            $t->boolean('active')->default(true);
            $t->index(['company_id', 'active', 'role', 'name']);
            $t->index(['company_id', 'licence_expires_on']);
        });

        $this->table('job_vehicles', function (Blueprint $t) {
            $t->foreignId('move_id')->constrained()->cascadeOnDelete();
            $t->foreignId('vehicle_id')->constrained();
            $t->date('from_date');
            $t->date('to_date');
            // A hired truck often comes with a driver who is not on the workers list.
            $t->string('driver_name', 80)->nullable();
            $t->string('driver_phone', 20)->nullable();
            $t->unique(['move_id', 'vehicle_id']);
            $t->index(['company_id', 'vehicle_id', 'from_date']);
            $t->index(['company_id', 'from_date', 'to_date']);
        });
        $this->table('job_workers', function (Blueprint $t) {
            $t->foreignId('move_id')->constrained()->cascadeOnDelete();
            $t->foreignId('worker_id')->constrained();
            $t->foreignId('job_vehicle_id')->nullable()->constrained()->cascadeOnDelete(); // set for the driver of that vehicle
            $t->date('from_date');
            $t->date('to_date');
            $t->decimal('days', 5, 1);
            $t->unsignedBigInteger('day_rate_paise')->default(0); // as it was when assigned
            $t->unique(['move_id', 'worker_id']);
            $t->index(['company_id', 'worker_id', 'from_date']);
            $t->index(['company_id', 'from_date', 'to_date']);
        });
        $this->table('accepted_warnings', function (Blueprint $t) {
            $t->foreignId('move_id')->constrained()->cascadeOnDelete();
            $t->string('warning_key', 120);
            $t->string('text', 300);
            $t->string('reason', 300);
            $t->foreignId('user_id')->constrained();
            $t->unique(['company_id', 'warning_key']);
        });

        $this->table('material_items', function (Blueprint $t) {
            $t->string('name', 80);
            $t->string('unit', 20);
            $t->decimal('low_stock', 10, 2)->default(0);
            $t->decimal('stock_qty', 10, 2)->default(0);
            $t->unsignedBigInteger('stock_value_paise')->default(0);
            $t->timestamp('low_told_at')->nullable();
            $t->boolean('active')->default(true);
            $t->unique(['company_id', 'name']);
        });
        $this->table('material_entries', function (Blueprint $t) {
            $t->foreignId('material_item_id')->constrained();
            $t->string('kind', 10); // purchase, issue, return, count
            $t->decimal('qty', 10, 2); // plus into the store, minus out of it
            $t->bigInteger('value_paise');
            $t->foreignId('move_id')->nullable()->constrained();
            $t->foreignId('vendor_id')->nullable()->constrained();
            $t->string('bill_number', 40)->nullable();
            $t->date('entry_date');
            $t->string('notes', 300)->nullable();
            $t->foreignId('user_id')->nullable()->constrained();
            $this->cancelled($t);
            $this->once($t);
            $t->index(['company_id', 'material_item_id', 'id']);
            $t->index(['company_id', 'move_id']);
        });

        $this->table('vendor_charges', function (Blueprint $t) {
            $t->foreignId('vendor_id')->constrained();
            $t->foreignId('move_id')->nullable()->constrained();
            $t->foreignId('job_vehicle_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('material_entry_id')->nullable()->constrained()->nullOnDelete();
            $t->string('description', 200);
            $t->unsignedBigInteger('amount_paise');
            $t->unsignedBigInteger('tax_paise')->default(0); // GST in the amount that the company claims back
            $t->string('bill_number', 40)->nullable();
            $t->date('charged_on');
            $t->foreignId('recorded_by')->nullable()->constrained('users');
            $this->cancelled($t);
            $this->once($t);
            $t->index(['company_id', 'vendor_id', 'charged_on']);
            $t->index(['company_id', 'move_id']);
        });
        $this->table('vendor_payments', function (Blueprint $t) {
            $t->foreignId('vendor_id')->constrained();
            $t->foreignId('move_id')->nullable()->constrained();
            $t->unsignedBigInteger('amount_paise');
            $t->string('mode', 10);
            $t->string('reference', 80)->nullable();
            $t->date('paid_on');
            $t->string('notes', 300)->nullable();
            $t->foreignId('recorded_by')->nullable()->constrained('users');
            $this->cancelled($t);
            $this->once($t);
            $t->index(['company_id', 'vendor_id', 'paid_on']);
            $t->index(['company_id', 'move_id']);
        });

        $this->table('trip_settlements', function (Blueprint $t) {
            $t->foreignId('move_id')->constrained();
            $t->foreignId('worker_id')->constrained();
            $t->unsignedBigInteger('advance_paise');
            $t->unsignedBigInteger('expense_paise');
            $t->bigInteger('balance_paise'); // plus: the worker returned it, minus: the company paid it
            $t->string('mode', 10)->nullable();
            $t->date('settled_on');
            $t->string('notes', 300)->nullable();
            $t->foreignId('settled_by')->nullable()->constrained('users');
            $t->index(['company_id', 'move_id']);
        });
        $this->table('trip_advances', function (Blueprint $t) {
            $t->foreignId('move_id')->constrained();
            $t->foreignId('worker_id')->constrained();
            $t->unsignedBigInteger('amount_paise');
            $t->string('mode', 10);
            $t->date('given_on');
            $t->string('notes', 300)->nullable();
            $t->foreignId('trip_settlement_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('recorded_by')->nullable()->constrained('users');
            $this->cancelled($t);
            $this->once($t);
            $t->index(['company_id', 'move_id']);
        });
        $this->table('trip_expenses', function (Blueprint $t) {
            $t->foreignId('move_id')->constrained();
            $t->string('kind', 10); // diesel, toll, labour, material, vendor, parking, other
            $t->unsignedBigInteger('amount_paise');
            $t->string('mode', 10);
            $t->foreignId('worker_id')->nullable()->constrained(); // who paid from their advance; empty means the office
            $t->foreignId('vendor_id')->nullable()->constrained();
            $t->date('spent_on');
            $t->string('notes', 300)->nullable();
            $t->string('status', 10); // pending, approved, rejected, cancelled
            $this->file($t);
            $t->foreignId('trip_settlement_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('recorded_by')->nullable()->constrained('users');
            $t->foreignId('decided_by')->nullable()->constrained('users');
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note', 200)->nullable();
            $this->once($t);
            $t->index(['company_id', 'status', 'spent_on']);
            $t->index(['company_id', 'move_id']);
            $t->index(['company_id', 'vendor_id']);
        });

        $this->table('condition_reports', function (Blueprint $t) {
            $t->foreignId('move_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 5); // car, bike
            $t->string('model', 80);
            $t->string('reg_number', 15)->nullable();
            $t->string('colour', 30)->nullable();
            foreach (['pickup', 'delivery'] as $stage) {
                $t->json($stage)->nullable();
                $t->timestamp($stage.'_at')->nullable();
                $t->foreignId($stage.'_by')->nullable()->constrained('users');
            }
            $t->index(['company_id', 'move_id']);
        });
        $this->table('condition_photos', function (Blueprint $t) {
            $t->foreignId('condition_report_id')->constrained()->cascadeOnDelete();
            $t->string('stage', 8);
            $t->string('path');
            $t->foreignId('user_id')->nullable()->constrained();
        });

        // The dispatch board and the profit report look jobs up by date, whatever their status.
        Schema::table('moves', fn (Blueprint $t) => $t->index(['company_id', 'loading_date']));
    }

    public function down(): void
    {
        Schema::table('moves', fn (Blueprint $t) => $t->dropIndex(['company_id', 'loading_date']));
        foreach (['condition_photos', 'condition_reports', 'trip_expenses', 'trip_advances', 'trip_settlements', 'vendor_payments', 'vendor_charges', 'material_entries', 'material_items',
            'accepted_warnings', 'job_workers', 'job_vehicles', 'workers', 'vehicle_documents', 'vehicles', 'vendors'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
