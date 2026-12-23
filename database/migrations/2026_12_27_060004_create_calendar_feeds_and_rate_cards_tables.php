<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One private calendar address for each person. Only its hash is kept, so it is shown once.
        Schema::create('calendar_feeds', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $t->char('token_hash', 64)->unique();
            $t->boolean('team')->default(false);
            $t->timestamp('last_read_at')->nullable();
            $t->timestamps();
        });
        Schema::create('rate_cards', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('name', 80);
            $t->json('rates');
            $t->json('vehicles');
            $t->boolean('is_default')->default(false);
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['company_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rate_cards');
        Schema::dropIfExists('calendar_feeds');
    }
};
