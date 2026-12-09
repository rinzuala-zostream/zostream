<?php

namespace App\Services;

use App\Models\New\Devices;
use App\Models\SessionTokenModel;
use Illuminate\Support\Facades\Schema;

final class SessionRevocationService
{
    public function revoke(SessionTokenModel $session, string $reason = 'logout'): bool
    {
        $session->delete();
        return true;
    }

    public function revokeDevice(Devices $device, string $reason = 'device_revoked'): int
    {
        if (! Schema::hasTable('session_tokens')) return 0;
        return SessionTokenModel::where('device_id', $device->device_token)
            ->where('user_id', $device->user_id)->delete();
    }

    public function revokeAccount(string $userId, string $reason = 'account_revoked'): int
    {
        if (! Schema::hasTable('session_tokens')) return 0;
        return SessionTokenModel::where('user_id', $userId)->delete();
    }
}
