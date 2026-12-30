<?php

namespace App\Http\Controllers\New;

use App\Http\Controllers\Controller;
use App\Models\MovieModel;
use App\Support\AdminAccess;
use App\Support\Catalog\PublicMovieCatalogCache;
use App\Support\MizoOnlyContent;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;

class SearchController extends Controller
{
    public function __construct(private readonly AdminAccess $adminAccess) {}

    public function search(Request $request)
    {
        if ($adminUserId = $this->adminAccess->authenticatedAdminId($request)) {
            $request->merge(['auth_user_id' => $adminUserId]);

            return app(MovieController::class)->searchForAdmin($request);
        }

        return $this->searchPublic($request);
    }

    /**
     * Search the customer-visible catalogue with a stable list response.
     */
    public function searchPublic(Request $request)
    {
        $query = strtolower(trim(preg_replace('/\s+/', ' ', $request->query('q', ''))));
        if (empty($query)) {
            return response()->json(['error' => 'Search query is required.'], 400);
        }

        $enabled = filter_var($request->query('is_enable', true), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $age = filter_var($request->query('age_restriction', false), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $userId = MizoOnlyContent::userId($request);
        $kidsMode = strtolower($request->header('X-Mode', '')) === 'kids'
            || $request->query('isChildMode') === 'true';
        $mizoOnly = empty($userId) || MizoOnlyContent::appliesTo($userId);
        $payload = app(PublicMovieCatalogCache::class)->remember('movie-search', [
            'query' => $query,
            'page' => Paginator::resolveCurrentPage(),
            'enabled_only' => $enabled ?? true,
            'include_age_restricted' => $age ?? false,
            'kids_mode' => $kidsMode,
            'mizo_only' => $mizoOnly,
        ], function () use ($query, $enabled, $age, $kidsMode, $mizoOnly): array {
            $response = $this->buildPublicSearch($query, $enabled ?? true, $age ?? false, $kidsMode, $mizoOnly);

            return ['status' => $response->getStatusCode(), 'body' => $response->getData(true)];
        });

        return response()->json($payload['body'], $payload['status']);
    }

    private function buildPublicSearch(
        string $rawQuery,
        bool $isEnableRequest,
        bool $ageRestriction,
        bool $isKidsMode,
        bool $onlyMizoUser
    ) {
        // ✅ Categories to hide (same default)
        $hiddenByPlatform = [
            '_default' => ['18+'],
        ];

        // ✅ Determine hidden categories
        $hiddenCategories = [];
        if (! $onlyMizoUser && $isKidsMode) {
            $hiddenCategories = $hiddenByPlatform['_default'];
        }

        // ✅ Skip check definitions
        $skipChecks = [
            'Hollywood' => fn ($m) => (int) ($m->isHollywood ?? 0) === 1,
            'Bollywood' => fn ($m) => (int) ($m->isBollywood ?? 0) === 1,
            'Mizo' => fn ($m) => (int) ($m->isMizo ?? 0) === 1,
            'Asian' => fn ($m) => (int) ($m->isKorean ?? 0) === 1,
            'Series' => fn ($m) => (int) ($m->isSeason ?? 0) === 1,
            'Documentary' => fn ($m) => (int) ($m->isDocumentary ?? 0) === 1,
            '18+' => fn ($m) => (int) ($m->isAgeRestricted ?? 0) === 1,
            'Animation' => fn ($m) => stripos((string) ($m->genre ?? ''), 'animation') !== false,
        ];

        $shouldSkip = function ($movie) use ($isKidsMode, $hiddenCategories, $skipChecks, $onlyMizoUser) {
            // ✅ Restrict non-Mizo content for Mizo-only user or empty user
            if ($onlyMizoUser && (int) ($movie->isMizo ?? 0) !== 1) {
                return true;
            }

            // ✅ Restrict non-child content for Kids Mode
            if ($isKidsMode && (int) ($movie->isChildMode ?? 0) !== 1) {
                return true;
            }

            // ✅ Apply hidden categories
            foreach ($hiddenCategories as $name) {
                if (isset($skipChecks[$name]) && $skipChecks[$name]($movie)) {
                    return true;
                }
            }

            return false;
        };

        // ✅ Clean query and setup
        $perPage = 20;

        // ✅ Step 1: Fulltext search
        $exactQuery = MovieModel::query();
        if ((new MovieModel)->getConnection()->getDriverName() === 'mysql') {
            $cleanQuery = $this->cleanFullTextInput($rawQuery).'*';
            $exactQuery
                ->selectRaw('*, MATCH(title, genre) AGAINST (? IN BOOLEAN MODE) AS relevance', [$cleanQuery])
                ->whereRaw('MATCH(title, genre) AGAINST (? IN BOOLEAN MODE)', [$cleanQuery])
                ->orderByDesc('relevance');
        } else {
            // Keep local/CI SQLite coverage equivalent without MySQL MATCH syntax.
            $exactQuery
                ->where(function ($query) use ($rawQuery) {
                    $query->where('title', 'LIKE', "{$rawQuery}%")
                        ->orWhere('genre', 'LIKE', "{$rawQuery}%");
                })
                ->orderBy('title');
        }

        $exactMatches = $exactQuery
            ->when($isEnableRequest, fn ($q) => $q->where('status', 'Published')->where('isEnable', 1))
            ->when(! $ageRestriction, fn ($q) => $q->where('isAgeRestricted', 0))
            ->when($onlyMizoUser, fn ($q) => $q->where('isMizo', 1)) // ✅ Mizo-only filter in query
            // The public contract is an item list, without totals. Avoid a
            // separate COUNT query for every keystroke/page request.
            ->simplePaginate($perPage);

        $filtered = $exactMatches->getCollection()
            ->reject($shouldSkip)
            ->values();

        if ($filtered->count() > 0) {
            $finalResults = $this->prioritizeSequels($filtered->toArray(), $rawQuery);
            $exactMatches->setCollection(collect($finalResults));

            return response()->json($filtered->values());
        }

        // ✅ Step 2: LIKE fallback
        $fallbackMatches = MovieModel::where(function ($q) use ($rawQuery) {
            $q->where('title', 'LIKE', "%{$rawQuery}%")
                ->orWhere('genre', 'LIKE', "%{$rawQuery}%")
                ->orWhereRaw('SOUNDEX(title) = SOUNDEX(?)', [$rawQuery]);
        })
            ->when($isEnableRequest, fn ($q) => $q->where('status', 'Published')->where('isEnable', 1))
            ->when(! $ageRestriction, fn ($q) => $q->where('isAgeRestricted', 0))
            ->when($onlyMizoUser, fn ($q) => $q->where('isMizo', 1)) // ✅ Mizo-only filter in query
            ->simplePaginate($perPage);

        $filteredFallback = $fallbackMatches->getCollection()
            ->reject($shouldSkip)
            ->values();

        if ($filteredFallback->count() > 0) {
            $finalResults = $this->prioritizeSequels($filteredFallback->toArray(), $rawQuery);
            $fallbackMatches->setCollection(collect($finalResults));

            return response()->json($filteredFallback->values());
        }

        return response()->json(['message' => 'No movies found for the given query.'], 404);
    }

    private function cleanFullTextInput(string $text): string
    {
        // Remove special characters for fulltext safety
        return preg_replace('/[^\p{L}\p{N}\s]/u', '', $text);
    }

    // ✅ Prioritize sequels (unchanged)
    private function prioritizeSequels(array $movies, string $query): array
    {
        $query = strtolower($query);

        usort($movies, function ($a, $b) use ($query) {
            $aTitle = strtolower($a['title']);
            $bTitle = strtolower($b['title']);

            $aScore = 0;
            $bScore = 0;

            if ($aTitle === $query) {
                $aScore += 10;
            }
            if ($bTitle === $query) {
                $bScore += 10;
            }

            if (str_starts_with($aTitle, $query)) {
                $aScore += 5;
            }
            if (str_starts_with($bTitle, $query)) {
                $bScore += 5;
            }

            if (strpos($aTitle, $query) !== false) {
                $aScore += 2;
            }
            if (strpos($bTitle, $query) !== false) {
                $bScore += 2;
            }

            if (preg_match('/\d+/', $aTitle)) {
                $aScore += 1;
            }
            if (preg_match('/\d+/', $bTitle)) {
                $bScore += 1;
            }

            return $bScore <=> $aScore;
        });

        return $movies;
    }
}
