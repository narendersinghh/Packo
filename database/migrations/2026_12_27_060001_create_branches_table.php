<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEXES = ['users' => null, 'leads' => 'created_at', 'moves' => 'loading_date', 'quotations' => 'created_at', 'invoices' => 'issue_date'];

    public function up(): void
    {
        Schema::create('branches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('name', 80);
            $t->text('address');
            $t->char('state_code', 2);
            $t->string('gstin', 15)->nullable();
            $t->string('phone', 20)->nullable();
            // Own number series. Without them the branch shares the company's series.
            $t->string('invoice_prefix', 5)->nullable();
            $t->string('credit_note_prefix', 5)->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['company_id', 'name']);
        });
        foreach (self::INDEXES as $table => $sort) {
            Schema::table($table, function (Blueprint $t) use ($sort, $table) {
                $t->foreignId('branch_id')->nullable()->constrained();
                $t->index(array_filter(['company_id', 'branch_id', $sort]), "{$table}_branch_index");
            });
        }
        // What the branch looked like on the day of issue, so that later changes never alter an issued invoice.
        Schema::table('invoices', fn (Blueprint $t) => $t->json('seller')->nullable());
    }

    public function down(): void
    {
        Schema::table('invoices', fn (Blueprint $t) => $t->dropColumn('seller'));
        foreach (array_keys(self::INDEXES) as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                $t->dropForeign(['branch_id']);
                $t->dropIndex("{$table}_branch_index");
                $t->dropColumn('branch_id');
            });
        }
        Schema::dropIfExists('branches');
    }
};
