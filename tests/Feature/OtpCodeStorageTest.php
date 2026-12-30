<?php

namespace Tests\Feature;

use App\Http\Controllers\New\DeviceController;
use App\Http\Controllers\OTPController;
use App\Http\Controllers\RequestOTPController;
use App\Http\Controllers\TokenController;
use App\Http\Controllers\VerifyOTPController;
use App\Http\Controllers\WhatsAppController;
use App\Services\OtpCodeHasher;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class OtpCodeStorageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('t', 32)), 'app.api_key' => 'test-api-key']);
        Schema::create('user', function (Blueprint $table) {
            $table->increments('num');
            $table->string('uid');
            $table->string('auth_phone');
            $table->string('country_code');
        });
        Schema::create('otp_requests', function (Blueprint $table) {
            $table->id();
            $table->string('user_id');
            $table->string('otp_code');
            $table->boolean('is_verified')->default(false);
            $table->dateTime('expires_at');
            $table->timestamps();
        });
        DB::table('user')->insert(['uid' => 'customer', 'auth_phone' => '9123456789', 'country_code' => '+91']);
    }

    private function controller(WhatsAppController $whatsapp): OTPController
    {
        return new OTPController($whatsapp, Mockery::mock(TokenController::class), Mockery::mock(DeviceController::class));
    }

    public function test_all_send_paths_store_a_code_that_matches_the_delivered_value(): void
    {
        foreach (['send', 'sendPhoneLogin', 'requestAccountDeletionOtp', 'legacy'] as $method) {
            $delivered = null;
            $whatsapp = Mockery::mock(WhatsAppController::class);
            $whatsapp->shouldReceive('send')->once()->andReturnUsing(function (Request $request) use (&$delivered) {
                $delivered = (string) $request->input('template_params.0');
                return response()->json(['status' => 'success']);
            });
            $request = Request::create('/', 'POST', [
                'user_id' => 'customer', 'phone_number' => '9123456789', 'country_code' => '+91',
            ]);
            $request->headers->set('X-Api-Key', 'test-api-key');
            $response = $method === 'legacy'
                ? (new RequestOTPController($whatsapp))->sendOTP($request)
                : $this->controller($whatsapp)->{$method}($request);
            $this->assertSame(200, $response->getStatusCode(), $response->getContent());
            $stored = DB::table('otp_requests')->first();
            $this->assertNotNull($delivered);
            $this->assertMatchesRegularExpression('/^\d{6}$/', $delivered);
            $this->assertStringStartsWith('otp-hmac-v1$', $stored->otp_code);
            $this->assertTrue(OtpCodeHasher::check($delivered, $stored->otp_code, 'customer'));
            $this->assertFalse(OtpCodeHasher::check($delivered, $stored->otp_code, 'another-user'));
            $this->assertNull($response->getData(true)['otp'] ?? null);
            $this->assertEqualsWithDelta(now()->addMinutes(5)->timestamp, strtotime($stored->expires_at), 2);
            DB::table('otp_requests')->delete();
        }
    }

    public function test_wrong_and_expired_codes_cannot_reach_token_generation_on_either_verifier(): void
    {
        $whatsapp = Mockery::mock(WhatsAppController::class);
        $shared = $this->controller($whatsapp);
        foreach ([$shared, new VerifyOTPController($shared)] as $controller) {
            DB::table('otp_requests')->insert([
                'user_id' => 'customer', 'otp_code' => OtpCodeHasher::make('102938', 'customer'),
                'expires_at' => now()->addMinutes(5), 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach (['000000', '326416'] as $wrongCode) {
                $response = $controller->verify(Request::create('/', 'POST', ['user_id' => 'customer', 'otp' => $wrongCode]));
                $this->assertSame(400, $response->getStatusCode());
                $this->assertSame('Invalid OTP', $response->getData(true)['message']);
                $this->assertSame(1, DB::table('otp_requests')->count());
            }
            DB::table('otp_requests')->update(['expires_at' => now()->subSecond()]);
            $response = $controller->verify(Request::create('/', 'POST', ['user_id' => 'customer', 'otp' => '102938']));
            $this->assertSame(400, $response->getStatusCode());
            $this->assertSame('OTP expired', $response->getData(true)['message']);
            DB::table('otp_requests')->delete();
        }
    }

    public function test_token_generation_failure_does_not_consume_the_code(): void
    {
        foreach ([false, true] as $legacy) {
            DB::table('otp_requests')->insert([
                'user_id' => 'customer', 'otp_code' => OtpCodeHasher::make('102938', 'customer'),
                'expires_at' => now()->addMinutes(5), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $tokens = Mockery::mock(TokenController::class);
            $tokens->shouldReceive('generateTokens')->once()->andThrow(new \RuntimeException('Temporary token failure'));
            $shared = new OTPController(Mockery::mock(WhatsAppController::class), $tokens, Mockery::mock(DeviceController::class));
            $controller = $legacy ? new VerifyOTPController($shared) : $shared;
            $response = $controller->verify(Request::create('/', 'POST', ['user_id' => 'customer', 'otp' => '102938']));
            $this->assertSame(500, $response->getStatusCode());
            $this->assertSame(1, DB::table('otp_requests')->count());
            DB::table('otp_requests')->delete();
        }
    }
}
