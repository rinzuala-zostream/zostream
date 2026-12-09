<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Keep revocation denials effective when retiring the Firebase outbox.
        if (Schema::hasTable('session_tokens') && Schema::hasColumn('session_tokens', 'revocation_state')) {
            DB::table('session_tokens')->whereIn('revocation_state', ['revoking', 'revoked'])->delete();
        }
        Schema::dropIfExists('chat_session_revocation_outbox');
        if (Schema::hasTable('session_tokens') && Schema::hasColumn('session_tokens', 'chat_access_issued')) {
            Schema::table('session_tokens', fn (Blueprint $table) => $table->dropColumn('chat_access_issued'));
        }
        // The jobs/failed_jobs tables also serve non-chat work. Remove only the
        // retired job classes, including retries, without purging shared queues.
        foreach (['jobs', 'failed_jobs'] as $table) {
            if (! Schema::hasTable($table)) continue;
            foreach (['DeliverChatPush', 'PromoteChatPublication', 'ProcessChatSessionRevocations'] as $job) {
                DB::table($table)->where('payload->displayName', 'App\\Jobs\\'.$job)->delete();
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Chat data removal is irreversible. Restore a backup to recover it.');
    }
};
