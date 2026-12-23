<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('error_logs', function (Blueprint $t) {
            $t->id();
            // 0 when nobody was signed in, so that the unique key below also covers those.
            $t->unsignedBigInteger('company_id')->default(0);
            $t->char('fingerprint', 40);
            $t->string('kind', 20);
            $t->string('type', 190);
            $t->string('message', 1000);
            $t->string('location', 300)->nullable();
            $t->text('details')->nullable();
            $t->text('trace')->nullable();
            $t->string('page', 300)->nullable();
            $t->string('browser', 300)->nullable();
            $t->string('version', 40)->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedInteger('times')->default(1);
            $t->boolean('came_back')->default(false);
            $t->timestamp('first_at')->nullable();
            $t->timestamp('last_at')->nullable();
            $t->timestamp('solved_at')->nullable();
            $t->unsignedBigInteger('solved_by')->nullable();
            $t->unique(['company_id', 'fingerprint']);
            $t->index(['company_id', 'solved_at', 'last_at']);
        });
        Schema::table('audit_logs', fn (Blueprint $t) => $t->index(['company_id', 'user_id', 'id']));
    }

    public function down(): void
    {
        Schema::dropIfExists('error_logs');
        Schema::table('audit_logs', fn (Blueprint $t) => $t->dropIndex(['company_id', 'user_id', 'id']));
    }
};
