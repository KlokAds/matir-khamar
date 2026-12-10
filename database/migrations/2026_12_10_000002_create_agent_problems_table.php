<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Problems a person reported through Momo (the owner, 10 Dec 2026: a bug told in the chat goes to Klok, who fixes it):
 * what was sent, Klok's number for it, and what Klok answered when it was fixed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_problems', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 200);
            $table->text('text');
            $table->string('page', 255)->nullable();
            $table->unsignedBigInteger('problem_id')->nullable();
            $table->string('status', 12); // sending, sent, failed, fixed, wont_fix, needs_owner
            $table->text('note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_problems');
    }
};
