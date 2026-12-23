<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A page at Razorpay where one customer pays one amount. Card details stay with Razorpay and never reach Packo.
        Schema::create('pay_links', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $t->foreignId('invoice_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('quotation_id')->nullable()->constrained()->nullOnDelete();
            $t->string('reference', 40)->unique();
            $t->string('provider_id', 60)->nullable();
            $t->string('order_id', 60)->nullable();
            $t->string('url', 300)->nullable();
            $t->unsignedBigInteger('amount_paise');
            $t->string('status', 10)->default('creating'); // creating, open, paid, cancelled, expired, failed
            $t->boolean('test')->default(false);
            $t->string('note', 300)->nullable(); // why it was cancelled, or what went wrong
            $t->timestamp('expires_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['company_id', 'provider_id']);
            $t->index(['company_id', 'order_id']);
            $t->index(['company_id', 'lead_id', 'status']);
            $t->index(['company_id', 'status', 'updated_at']);
        });
        // One row for each payment at Razorpay. The unique id makes sure that it reaches the books once.
        Schema::create('online_payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $t->foreignId('pay_link_id')->constrained()->cascadeOnDelete();
            $t->string('provider_id', 60);
            $t->unsignedBigInteger('amount_paise');
            $t->string('method', 20)->nullable();
            $t->string('status', 10); // captured, failed
            $t->string('error', 300)->nullable();
            $t->foreignId('payment_id')->nullable()->constrained()->nullOnDelete(); // the money receipt
            $t->timestamp('paid_at')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'provider_id']);
            $t->index(['company_id', 'lead_id']);
        });
        Schema::create('online_refunds', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $t->foreignId('online_payment_id')->constrained()->cascadeOnDelete();
            $t->string('provider_id', 60);
            $t->unsignedBigInteger('amount_paise');
            $t->string('status', 10); // pending, processed, failed
            $t->foreignId('payment_id')->nullable()->constrained()->nullOnDelete(); // the refund voucher
            $t->timestamps();
            $t->unique(['company_id', 'provider_id']);
            $t->index(['company_id', 'lead_id', 'status']);
        });
    }

    public function down(): void
    {
        foreach (['online_refunds', 'online_payments', 'pay_links'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
