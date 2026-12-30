<?php

namespace App\Services;

use Illuminate\Support\Facades\Hash;
use RuntimeException;

final class OtpCodeHasher
{
    private const PREFIX = 'otp-hmac-v1$';

    /**
     * Short-lived random codes use a keyed digest, rather than a password KDF.
     * A database-only disclosure cannot check guesses without the application
     * secret. Salt and user binding prevent sharing digests between challenges.
     */
    public static function make(string $code, string $userId): string
    {
        $key = config('app.key');
        if (! is_string($key) || $key === '') {
            throw new RuntimeException('An application key is required for OTP storage.');
        }

        $salt = bin2hex(random_bytes(16));

        return self::PREFIX.$salt.'$'.self::digest($code, $userId, $salt, $key);
    }

    public static function check(string $code, string $stored, string $userId): bool
    {
        if (! str_starts_with($stored, self::PREFIX)) {
            // Existing codes remain usable for their original five-minute TTL.
            // Expiry, rate limits and consumption are enforced by the caller.
            try {
                return Hash::check($code, $stored);
            } catch (RuntimeException) {
                return false;
            }
        }

        $parts = explode('$', $stored);
        if (count($parts) !== 3 || ! preg_match('/\A[0-9a-f]{32}\z/', $parts[1])
            || ! preg_match('/\A[0-9a-f]{64}\z/', $parts[2])) {
            return false;
        }

        $keys = array_merge([config('app.key')], config('app.previous_keys', []));
        foreach ($keys as $key) {
            if (is_string($key) && $key !== ''
                && hash_equals($parts[2], self::digest($code, $userId, $parts[1], $key))) {
                return true;
            }
        }

        return false;
    }

    private static function digest(string $code, string $userId, string $salt, string $key): string
    {
        return hash_hmac('sha256', "zostream:otp:v1\0".strlen($userId).':'.$userId.$salt.$code, $key);
    }
}
