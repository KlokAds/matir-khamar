<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A message to Momo can answer one earlier message (swipe to reply): {id, mine, text}, taken from the
 * chat on the server, never from what the phone sends.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_messages', function (Blueprint $table) {
            $table->json('reply_to')->nullable()->after('drafts');
        });
    }

    public function down(): void
    {
        Schema::table('agent_messages', function (Blueprint $table) {
            $table->dropColumn('reply_to');
        });
    }
};
