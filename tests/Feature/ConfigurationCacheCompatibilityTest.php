<?php

namespace Tests\Feature;

use App\Http\Controllers\New\PaymentController;
use Tests\TestCase;

class ConfigurationCacheCompatibilityTest extends TestCase
{
    private function withAllowlistEnvironment(string $value, callable $run): void
    {
        $key = 'APPLE_IAP_USER_IDS';
        $priorProcess = getenv($key);
        $priorEnv = $_ENV[$key] ?? null;
        $priorServer = $_SERVER[$key] ?? null;
        try {
            putenv($key.'='.$value);
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
            $run();
        } finally {
            $priorProcess === false ? putenv($key) : putenv($key.'='.$priorProcess);
            if ($priorEnv === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $priorEnv;
            }
            if ($priorServer === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $priorServer;
            }
        }
    }

    private function allowed(string $user): bool
    {
        $class = new \ReflectionClass(PaymentController::class);

        return $class->getMethod('isAppleIapAllowedUser')->invoke($class->newInstanceWithoutConstructor(), $user);
    }

    public function test_allowlist_is_loaded_into_configuration_with_the_existing_parsing_rules(): void
    {
        $this->withAllowlistEnvironment(' alice, bob , , ', function () {
            $services = require config_path('services.php');
            $this->assertSame(['alice', 'bob'], $services['apple_server']['allowed_user_ids']);
        });
    }

    public function test_payment_policy_uses_the_config_snapshot_when_runtime_environment_changes(): void
    {
        config(['services.apple_server.allowed_user_ids' => ['alice']]);
        $this->withAllowlistEnvironment('bob', function () {
            $this->assertTrue($this->allowed(' alice '));
            $this->assertFalse($this->allowed('bob'));
            $this->assertFalse($this->allowed(''));
        });
    }

    public function test_explicit_empty_environment_remains_deny_all(): void
    {
        $this->withAllowlistEnvironment('', function () {
            $services = require config_path('services.php');
            config(['services.apple_server.allowed_user_ids' => $services['apple_server']['allowed_user_ids']]);
            $this->assertSame([], $services['apple_server']['allowed_user_ids']);
            $this->assertFalse($this->allowed('alice'));
        });
    }
}
