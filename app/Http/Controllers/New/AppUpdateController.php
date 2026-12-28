<?php

namespace App\Http\Controllers\New;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Http\HttpClientOptions;

class AppUpdateController extends Controller
{
    private const VERSION_FIELDS = [
        'update' => 'v_code',
        'ios_update' => 'v_code',
        'lg_tv_update' => 'version',
        'sam_tv_update' => 'version',
        'tv_update' => 'v',
        'windows_update' => 'version',
        'macos_update' => 'version',
    ];

    private $database;

    private function database()
    {
        if ($this->database !== null) {
            return $this->database;
        }

        $databaseUrl = config('firebase.database_url');
        $credentials = config('firebase.credentials');

        if (empty($databaseUrl)) {
            throw new \RuntimeException('FIREBASE_DATABASE_URL is missing in .env');
        }

        if (empty($credentials) || ! file_exists($credentials)) {
            throw new \RuntimeException('Firebase credentials file not found: '.$credentials);
        }

        $firebase = (new Factory)
            ->withHttpClientOptions(HttpClientOptions::default()->withConnectTimeout(2.0)->withTimeout(4.0))
            ->withServiceAccount($credentials)
            ->withDatabaseUri($databaseUrl);

        return $this->database = $firebase->createDatabase();
    }

    public function index()
    {
        try {
            $updates = [];

            foreach (array_keys(self::VERSION_FIELDS) as $platform) {
                $value = $this->releaseValue($platform);

                if (is_array($value)) {
                    $updates[$platform] = $this->normalizeConfig($platform, $value);
                }
            }

            return response()->json([
                'status' => true,
                'data' => $updates,
            ]);
        } catch (\Throwable $error) {
            return $this->firebaseErrorResponse($error, 'Failed to fetch app updates');
        }
    }

    public function show(string $platform)
    {
        if (! $this->isValidPlatform($platform)) {
            return $this->invalidPlatformResponse();
        }

        try {
            $value = $this->releaseValue($platform);

            if (! is_array($value)) {
                return response()->json([
                    'status' => false,
                    'message' => 'App update configuration not found',
                ], 404);
            }

            return response()->json([
                'status' => true,
                'data' => $this->normalizeConfig($platform, $value),
            ]);
        } catch (\Throwable $error) {
            return $this->firebaseErrorResponse($error, 'Failed to fetch app update');
        }
    }

    public function update(Request $request, string $platform)
    {
        if (! $this->isValidPlatform($platform)) {
            return $this->invalidPlatformResponse();
        }

        $versionField = self::VERSION_FIELDS[$platform];
        $numericVersion = in_array($platform, ['update', 'ios_update', 'tv_update'], true);
        $desktop = in_array($platform, ['windows_update', 'macos_update'], true);
        $rules = [
            'enabled' => ['nullable', 'boolean'],
            'force' => ['required', 'boolean'],
            'url' => ['nullable', 'string', 'max:2048'],
            $versionField => $numericVersion
                ? ['required', 'integer', 'min:0']
                : ['nullable', 'string', 'max:100'],
        ];
        if ($desktop) {
            $rules['version'] = ['required', 'string', 'max:100', 'regex:/\A\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?\z/'];
            $rules['url'] = [Rule::requiredIf($request->boolean('force')), 'nullable', 'url:https', 'max:2048'];
        }

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();
        $config = [
            'enabled' => (bool) ($validated['enabled'] ?? true),
            'force' => (bool) $validated['force'],
            'url' => $validated['url'] ?? '',
            $versionField => $validated[$versionField] ?? '',
        ];

        try {
            $savedConfig = $this->withReleaseLock($platform, function () use ($platform, $config): array {
                $reference = $this->database()->getReference($platform);
                $reference->update($config);
                $stored = $reference->getValue();

                if (! is_array($stored)) {
                    throw new \RuntimeException('Firebase did not return the saved app release configuration.');
                }

                $savedConfig = $this->normalizeConfig($platform, $stored);

                if ($savedConfig['enabled'] !== $config['enabled']) {
                    throw new \RuntimeException('Firebase did not persist the app release enabled state.');
                }

                $this->cacheRelease($platform, ['value' => $stored], 15);

                return $savedConfig;
            });

            return response()->json([
                'status' => true,
                'message' => 'App update configuration saved',
                'data' => $savedConfig,
            ]);
        } catch (\Throwable $error) {
            return $this->firebaseErrorResponse($error, 'Failed to save app update');
        }
    }

    private function isValidPlatform(string $platform): bool
    {
        return array_key_exists($platform, self::VERSION_FIELDS);
    }

    private function releaseKey(string $platform): string
    {
        return 'app-release:v1:'.hash('sha256', (string) config('firebase.database_url')).':'.$platform;
    }

    private function cachedRelease(string $platform): ?array
    {
        try {
            $value = Cache::get($this->releaseKey($platform));

            return is_array($value) ? $value : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function cacheRelease(string $platform, array $value, int $seconds): void
    {
        try {
            Cache::put($this->releaseKey($platform), $value, $seconds);
        } catch (\Throwable $error) {
            // Firebase remains authoritative; a successful save is not retried.
            Log::warning('App release cache could not be updated.', ['exception' => $error]);
        }
    }

    private function releaseValue(string $platform): mixed
    {
        $cached = $this->cachedRelease($platform);
        if ($cached !== null) {
            return $this->cachedReleaseValue($cached);
        }

        $read = function () use ($platform): mixed {
            $cached = $this->cachedRelease($platform);
            if ($cached !== null) {
                return $this->cachedReleaseValue($cached);
            }

            try {
                $value = $this->database()->getReference($platform)->getValue();
            } catch (\Throwable $error) {
                $this->cacheRelease($platform, ['unavailable' => true], 3);
                throw $error;
            }
            $this->cacheRelease($platform, ['value' => $value], is_array($value) ? 15 : 5);

            return $value;
        };

        return $this->withReleaseLock($platform, $read);
    }

    private function cachedReleaseValue(array $cached): mixed
    {
        if ($cached['unavailable'] ?? false) {
            throw new \RuntimeException('App release configuration is temporarily unavailable.');
        }

        return $cached['value'] ?? null;
    }

    private function withReleaseLock(string $platform, callable $operation): mixed
    {
        $started = false;
        $completed = false;
        $result = null;
        try {
            return Cache::lock($this->releaseKey($platform).':refresh', 20)->block(5,
                function () use ($operation, &$started, &$completed, &$result) {
                    $started = true;
                    $result = $operation();
                    $completed = true;

                    return $result;
                });
        } catch (LockTimeoutException $error) {
            throw $error;
        } catch (\Throwable $error) {
            if ($completed) {
                return $result;
            }
            if ($started) {
                throw $error;
            }

            // Failed cache/lock setup falls back to the original Firebase path.
            return $operation();
        }
    }

    private function invalidPlatformResponse()
    {
        return response()->json([
            'status' => false,
            'message' => 'Invalid app update platform',
            'allowed_platforms' => array_keys(self::VERSION_FIELDS),
        ], 422);
    }

    private function normalizeConfig(string $platform, array $value): array
    {
        $versionField = self::VERSION_FIELDS[$platform];

        return [
            'platform' => $platform,
            'enabled' => ($value['enabled'] ?? true) !== false,
            'force' => ($value['force'] ?? false) === true,
            'url' => is_string($value['url'] ?? null) ? $value['url'] : '',
            'version' => $value[$versionField] ?? '',
            $versionField => $value[$versionField] ?? '',
        ];
    }

    private function firebaseErrorResponse(\Throwable $error, string $message)
    {
        Log::error($message, [
            'exception' => $error,
        ]);

        return response()->json([
            'status' => false,
            'message' => $message,
        ], 500);
    }
}
