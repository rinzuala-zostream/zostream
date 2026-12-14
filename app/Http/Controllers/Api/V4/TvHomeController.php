<?php

namespace App\Http\Controllers\Api\V4;

use App\Http\Controllers\Controller;
use App\Services\HomeRecommendationService;
use App\Services\HomeSectionLayoutService;
use App\Support\Api\V4Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Small, cacheable Home payload for webOS and Tizen clients.
 *
 * Unlike the general recommendation endpoint, this deliberately builds only
 * the shelves the TV will render and removes fields that are not used by a
 * Home card. Individual shelves can be requested later with `section`.
 */
class TvHomeController extends Controller
{
    public function __construct(
        private readonly HomeRecommendationService $recommendations,
        private readonly HomeSectionLayoutService $layout,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $platform = (string) data_get($request->attributes->get('client_context'), 'platform', '');
        if (! in_array($platform, ['webos', 'tizen'], true)) {
            return V4Response::error('TV_CLIENT_REQUIRED', 'This endpoint is for Samsung and LG TV clients.', 403);
        }

        // Query strings are always text. Normalize the explicit false/true
        // value emitted by TV fetch clients before Laravel's boolean rule.
        $rawAgeRestriction = $request->query('age_restriction');
        if ($rawAgeRestriction !== null) {
            $ageRestriction = filter_var(
                $rawAgeRestriction,
                FILTER_VALIDATE_BOOLEAN,
                FILTER_NULL_ON_FAILURE
            );
            if ($ageRestriction !== null) {
                $request->merge(['age_restriction' => $ageRestriction]);
            }
        }

        $request->merge([
            'content_mode' => strtolower(trim((string) $request->header('X-Mode', 'adult'))),
        ]);

        $validated = $request->validate([
            'section' => ['nullable', 'string', 'max:100', 'regex:/\A[a-z][a-z0-9_]*\z/'],
            'shelves' => ['nullable', 'integer', 'min:1', 'max:4'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:10'],
            'content_mode' => ['required', 'string', Rule::in(['adult', 'kids'])],
            'age_restriction' => ['nullable', 'boolean'],
        ]);

        $userId = trim((string) $request->input('auth_user_id', ''));
        if ($userId === '') {
            return V4Response::error('UNAUTHENTICATED', 'An authenticated user is required.', 401);
        }

        $sectionLayout = $this->sectionsForRequest($validated);
        $perPage = (int) ($validated['per_page'] ?? 6);
        $contentMode = $validated['content_mode'];
        $includeAgeRestricted = $request->boolean('age_restriction');
        $sources = array_values(array_unique(array_column($sectionLayout, 'source_key')));
        sort($sources);

        $cacheKey = sprintf(
            'tv-home:v1:%s:%s:%s:%d:%d:%s',
            hash('sha256', $userId),
            $contentMode,
            (int) $includeAgeRestricted,
            $perPage,
            count($sectionLayout),
            hash('sha256', json_encode($sources, JSON_THROW_ON_ERROR))
        );

        try {
            $payload = Cache::flexible($cacheKey, [30, 300], function () use (
                $userId,
                $perPage,
                $contentMode,
                $includeAgeRestricted,
                $sources,
                $sectionLayout
            ): array {
                $homepage = $this->recommendations->homepage(
                    $userId,
                    $perPage,
                    $contentMode,
                    $includeAgeRestricted,
                    $sources,
                    false,
                );

                return [
                    'content_mode' => $contentMode,
                    'section_order' => array_map(fn (array $section): array => [
                        'key' => $section['key'],
                        'source_key' => $section['source_key'],
                        'title' => $section['key'] === 'ppv_seasons' ? 'PPV' : $section['title'],
                        'position' => $section['position'],
                    ], $sectionLayout),
                    'sections' => $this->compactSections($homepage, $sectionLayout, $perPage),
                ];
            }, ['seconds' => 30]);
        } catch (Throwable $exception) {
            report($exception);

            return V4Response::error('TV_HOME_UNAVAILABLE', 'Home is temporarily unavailable.', 503);
        }

        return V4Response::success($payload);
    }

    private function sectionsForRequest(array $validated): array
    {
        if (isset($validated['section'])) {
            $section = $this->layout->definition($validated['section']);
            if ($section === null || ! $section['is_enabled']) {
                throw ValidationException::withMessages(['section' => ['The selected shelf is unavailable.']]);
            }

            return [$section];
        }

        return array_slice(
            $this->layout->enabled(),
            0,
            (int) ($validated['shelves'] ?? 2)
        );
    }

    private function compactSections(array $homepage, array $layout, int $perPage): array
    {
        $sections = [];

        foreach ($layout as $definition) {
            $raw = $homepage[$definition['source_key']] ?? [];
            $items = is_array($raw) && isset($raw['items']) ? $raw['items'] : $raw;
            if (! is_array($items)) {
                $items = [];
            }

            $cards = array_values(array_filter(array_map(
                fn ($item) => is_array($item) ? $this->compactCard($item) : null,
                array_slice($items, 0, $perPage)
            )));

            if ($cards !== []) {
                $sections[$definition['key']] = [
                    'items' => $cards,
                    'pagination' => [
                        'current_page' => 1,
                        'per_page' => $perPage,
                        'returned' => count($cards),
                        'has_more' => count($items) > $perPage,
                    ],
                ];
            }
        }

        return $sections;
    }

    private function compactCard(array $item): array
    {
        $image = $this->firstImage($item);

        return array_filter([
            'id' => $item['id'] ?? null,
            'num' => $item['num'] ?? null,
            'title' => $item['title'] ?? null,
            'genre' => $item['genre'] ?? null,
            'release_on' => $item['release_on'] ?? null,
            'create_date' => $item['create_date'] ?? null,
            // Home clients always prefer this small-card image field.
            'image' => $image ?: null,
            'watchHistoryPosition' => $item['watchHistoryPosition'] ?? $item['position'] ?? null,
            'watchHistoryDuration' => $item['watchHistoryDuration'] ?? $item['duration'] ?? null,
        ], static fn ($value): bool => $value !== null && $value !== '');
    }

    private function firstImage(array $item): string
    {
        foreach (['opt_cover_url', 'opt_poster_url', 'cover_img', 'poster', 'thumbnail', 'title_img'] as $key) {
            $value = trim((string) ($item[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }
}
