<?php

namespace Tests\Unit;

use App\Services\OtpCodeHasher;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class OtpCodeHasherTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('a', 32)), 'app.previous_keys' => []]);
    }

    public function test_codes_are_salted_and_require_the_correct_user_code_and_secret(): void
    {
        $stored = OtpCodeHasher::make('102938', 'customer-a');
        $this->assertNotSame($stored, OtpCodeHasher::make('102938', 'customer-a'));
        $this->assertLessThanOrEqual(255, strlen($stored));
        $this->assertTrue(OtpCodeHasher::check('102938', $stored, 'customer-a'));
        $this->assertFalse(OtpCodeHasher::check('102939', $stored, 'customer-a'));
        $this->assertFalse(OtpCodeHasher::check('102938', $stored, 'customer-b'));
        config(['app.key' => 'base64:'.base64_encode(str_repeat('b', 32))]);
        $this->assertFalse(OtpCodeHasher::check('102938', $stored, 'customer-a'));
    }

    public function test_key_rotation_accepts_only_explicit_previous_keys(): void
    {
        $oldKey = config('app.key');
        $stored = OtpCodeHasher::make('102938', 'customer-a');
        config(['app.key' => 'replacement-key', 'app.previous_keys' => [$oldKey]]);
        $this->assertTrue(OtpCodeHasher::check('102938', $stored, 'customer-a'));
        config(['app.previous_keys' => []]);
        $this->assertFalse(OtpCodeHasher::check('102938', $stored, 'customer-a'));
    }

    public function test_legacy_password_hashes_remain_verifiable(): void
    {
        $stored = Hash::make('102938');
        $this->assertTrue(OtpCodeHasher::check('102938', $stored, 'customer-a'));
        $this->assertFalse(OtpCodeHasher::check('000000', $stored, 'customer-a'));
    }

    public function test_malformed_storage_and_missing_keys_fail_closed(): void
    {
        foreach (['', 'plaintext', 'otp-hmac-v1$', 'otp-hmac-v1$bad$bad',
            'otp-hmac-v1$'.str_repeat('a', 32).'$'.str_repeat('a', 64).'$extra'] as $stored) {
            $this->assertFalse(OtpCodeHasher::check('102938', $stored, 'customer-a'));
        }
        $stored = OtpCodeHasher::make('102938', 'customer-a');
        config(['app.key' => '']);
        $this->assertFalse(OtpCodeHasher::check('102938', $stored, 'customer-a'));
        $this->expectException(\RuntimeException::class);
        OtpCodeHasher::make('102938', 'customer-a');
    }

    public function test_tampering_with_the_salt_or_digest_rejects_the_code(): void
    {
        $stored = OtpCodeHasher::make('102938', 'customer-a');
        $parts = explode('$', $stored);
        $parts[1][0] = $parts[1][0] === 'a' ? 'b' : 'a';
        $this->assertFalse(OtpCodeHasher::check('102938', implode('$', $parts), 'customer-a'));
        $parts = explode('$', $stored);
        $parts[2][0] = $parts[2][0] === 'a' ? 'b' : 'a';
        $this->assertFalse(OtpCodeHasher::check('102938', implode('$', $parts), 'customer-a'));
    }
}
