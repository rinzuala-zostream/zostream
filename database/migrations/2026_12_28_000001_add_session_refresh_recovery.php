<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasIndex('session_tokens', ['refresh_token'])) {
            Schema::table('session_tokens', function (Blueprint $table): void {
                $table->index('refresh_token', 'session_tokens_refresh_lookup_index');
            });
        }
        Schema::table('session_tokens', function (Blueprint $table): void {
            $table->string('previous_refresh_token', 71)->nullable()->index();
            $table->text('refresh_recovery')->nullable();
            $table->timestamp('refresh_recovery_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasIndex('session_tokens', 'session_tokens_refresh_lookup_index')) {
            Schema::table('session_tokens', function (Blueprint $table): void {
                $table->dropIndex('session_tokens_refresh_lookup_index');
            });
        }
        Schema::table('session_tokens', function (Blueprint $table): void {
            $table->dropIndex(['previous_refresh_token']);
            $table->dropColumn(['previous_refresh_token', 'refresh_recovery', 'refresh_recovery_expires_at']);
        });
    }
};
