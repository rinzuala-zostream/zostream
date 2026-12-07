<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Deploy tracking-aware API/queue workers before running this migration.
        Schema::table('session_tokens', function (Blueprint $table): void {
            // Treat pre-rollout sessions conservatively: some may already have
            // Firebase grants. Newly created sessions have no chat access.
            $table->boolean('chat_access_issued')->default(true);
        });
        Schema::table('session_tokens', function (Blueprint $table): void {
            $table->boolean('chat_access_issued')->default(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('session_tokens', function (Blueprint $table): void {
            $table->dropColumn('chat_access_issued');
        });
    }
};
