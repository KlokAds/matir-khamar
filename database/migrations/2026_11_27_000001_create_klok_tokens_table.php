<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tokens for Klok, the owner's PC assistant, to keep the books over /mcp. Only a hash of each
 * token is kept; the token itself is shown once by `php artisan klok:token`. A token works
 * with its owner's permissions while that owner is active, and entries it makes are booked
 * by the "Klok" user, so every page and the audit log show they came from Klok.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('klok_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('token_hash', 64)->unique();
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('klok_tokens');
    }
};
