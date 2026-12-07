<?php

namespace App\Services\Chat;

use App\Models\SessionTokenModel;
use App\Models\New\Devices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Jobs\ProcessChatSessionRevocations;

final class ChatSessionRevocationService
{
    public function __construct(private readonly FirebaseChatStore $store) {}

    public function binding(SessionTokenModel $session): string
    {
        return hash('sha256', (string) $session->getKey().':'.$session->device_id);
    }

    public function recordChatAccess(SessionTokenModel $session): void
    {
        if (! Schema::hasColumn('session_tokens', 'chat_access_issued')) return;
        // Commit before Firebase I/O: an ambiguous Firebase response must not
        // leave a potentially live grant classified as unused.
        DB::transaction(function () use ($session): void {
            $current = SessionTokenModel::whereKey($session->getKey())->lockForUpdate()->first();
            abort_unless($current && ! in_array($current->revocation_state, ['revoking', 'revoked'], true), 401);
            if (! $current->chat_access_issued) $current->forceFill(['chat_access_issued' => true])->save();
        });
    }

    public function revoke(SessionTokenModel $session, string $reason = 'logout', bool $dispatchRecovery = true): bool
    {
        if (Schema::hasColumn('session_tokens', 'chat_access_issued')) {
            $unused = DB::transaction(function () use ($session): bool {
                $current = SessionTokenModel::whereKey($session->getKey())->lockForUpdate()->first();
                if (! $current) return false;
                if ($current->chat_access_issued) return false;
                // A session that never requested chat access has nothing to
                // revoke in RTDB. Serialize this decision against chat grants.
                $current->delete();
                return true;
            });
            if ($unused) return true;
        }
        $binding = $this->binding($session);
        if (! Schema::hasColumn('session_tokens', 'revocation_state') || ! Schema::hasTable('chat_session_revocation_outbox')) {
            try { $this->store->update(["access/{$session->user_id}/$binding" => null]); return true; }
            catch (\Throwable $e) { report($e); return false; }
        }
        DB::transaction(function () use ($session, $binding, $reason): void {
            $current = SessionTokenModel::whereKey($session->getKey())->lockForUpdate()->first();
            if (! $current) return;
            $current->forceFill(['revocation_state' => 'revoking', 'revoked_at' => now()])->save();
            DB::table('chat_session_revocation_outbox')->updateOrInsert(
                ['session_token_id' => $current->getKey(), 'binding' => $binding],
                ['user_id' => $current->user_id, 'device_id' => $current->device_id, 'reason' => $reason,
                    'status' => 'pending', 'available_at' => now(), 'updated_at' => now(), 'created_at' => now()]
            );
        });
        // SQL state is durable before a worker projects it to Firebase.
        // Duplicate jobs are harmless because the outbox row is idempotent.
        if ($dispatchRecovery) {
            ProcessChatSessionRevocations::dispatch()->afterCommit();
        }

        try {
            $this->store->update(["access/{$session->user_id}/$binding" => null, "session_revocations/{$session->user_id}/$binding" => ['revoked_at' => now()->valueOf(), 'reason' => $reason]]);
        } catch (\Throwable $e) {
            DB::table('chat_session_revocation_outbox')->where('session_token_id', $session->getKey())->where('binding', $binding)
                ->update(['status' => 'pending', 'attempts' => DB::raw('attempts + 1'), 'last_error' => $e->getMessage(), 'available_at' => now()->addSeconds(5), 'updated_at' => now()]);
            report($e);
            return false;
        }

        DB::transaction(function () use ($session, $binding): void {
            DB::table('chat_session_revocation_outbox')->where('session_token_id', $session->getKey())->where('binding', $binding)
                ->update(['status' => 'completed', 'updated_at' => now()]);
            SessionTokenModel::whereKey($session->getKey())->delete();
        });
        return true;
    }

    public function processPending(int $limit = 50): int
    {
        if (! Schema::hasTable('chat_session_revocation_outbox')) return 0;
        $rows = DB::table('chat_session_revocation_outbox')->where('status', 'pending')->where('available_at', '<=', now())->limit($limit)->get();
        $done = 0;
        foreach ($rows as $row) {
            $session = new SessionTokenModel(['user_id' => $row->user_id, 'device_id' => $row->device_id]);
            $session->id = $row->session_token_id;
            if ($this->revoke($session, $row->reason, false)) ++$done;
        }
        return $done;
    }

    public function revokeDevice(Devices $device, string $reason = 'device_revoked'): int
    {
        if (! Schema::hasTable('session_tokens')) return 0;
        $count = 0;
        SessionTokenModel::where('device_id', $device->device_token)->where('user_id', $device->user_id)->get()
            ->each(function (SessionTokenModel $session) use (&$count, $reason): void { if ($this->revoke($session, $reason)) ++$count; });
        return $count;
    }

    public function revokeAccount(string $userId, string $reason = 'account_revoked'): int
    {
        if (! Schema::hasTable('session_tokens')) return 0;
        $count = 0;
        SessionTokenModel::where('user_id', $userId)->get()
            ->each(function (SessionTokenModel $session) use (&$count, $reason): void { if ($this->revoke($session, $reason)) ++$count; });
        return $count;
    }
}
