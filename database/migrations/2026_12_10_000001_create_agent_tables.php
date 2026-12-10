<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The in-app assistant (the AI button at the bottom right): each user's chat, the turns sent
 * to Klok's hub with the one-turn key that lets the AI read the books as that user, and the
 * drafts it makes. A draft is never booked until the user taps confirm; what it books carries
 * via = agent and the draft it came from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_turns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 10); // queued, done, failed, busy
            $table->string('token_hash', 64)->unique();
            $table->timestamp('token_expires_at');
            $table->json('engine')->nullable();
            $table->json('error')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'status']);
        });

        Schema::create('agent_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('conversation')->default(1);
            $table->uuid('turn_id')->nullable()->index();
            $table->string('role', 10); // user, assistant, note
            $table->text('text');
            $table->json('images')->nullable();
            $table->json('drafts')->nullable();
            $table->string('page', 255)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'conversation', 'id']);
        });

        Schema::create('agent_drafts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('turn_id')->index();
            $table->string('tool', 60);
            $table->json('args');
            $table->json('preview');
            $table->string('status', 10); // pending, saved, discarded, undone
            $table->json('result')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained();
            $table->timestamp('saved_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
        });

        Schema::table('journal_entries', function (Blueprint $table) {
            $table->string('via', 10)->nullable()->after('created_by');
            $table->ulid('agent_draft_id')->nullable()->after('via');
        });
    }

    public function down(): void
    {
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropColumn(['via', 'agent_draft_id']);
        });
        Schema::dropIfExists('agent_drafts');
        Schema::dropIfExists('agent_messages');
        Schema::dropIfExists('agent_turns');
    }
};
