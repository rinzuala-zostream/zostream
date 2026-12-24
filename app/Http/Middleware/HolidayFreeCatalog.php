<?php

namespace App\Http\Middleware;

use App\Services\HolidayFreeAccess;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class HolidayFreeCatalog
{
    public function __construct(private readonly HolidayFreeAccess $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('GET') || ! $response instanceof JsonResponse
            || ! $response->isSuccessful() || $request->is('api/v4/admin/*')
            || $request->hasHeader('admin')
            || strtolower((string) $request->header('X-Client-Platform')) === 'admin') {
            return $response;
        }

        // Explicit read actions only: never alter admin editing, billing,
        // subscription, offline licences, channel access or playback responses.
        $actions = [
            'MovieController' => ['getMovies', 'getById', 'filter', 'genre', 'latestUpdates', 'publicCatalogIndex', 'publicLatestUpdates'],
            'DetailsController' => ['getDetails'],
            'SearchController' => ['search', 'searchMovies', 'searchPublic'],
            'MovieSearchController' => ['search'],
            'AlsoLikeController' => ['alsoLike'],
            'SeasonController' => ['index', 'show'],
            'EpisodeController' => ['index', 'show', 'getBySeason', 'getById'],
            'CatalogController' => ['index', 'home', 'search', 'filter', 'genres', 'show', 'details', 'recommendations', 'latest', 'season', 'episode'],
            'HomeRecommendationController' => ['home'],
        ];
        $route = $request->route();
        $controller = $route ? class_basename($route->getActionName()) : '';
        [$class, $method] = array_pad(explode('@', $controller, 2), 2, '');
        if (! in_array($method, $actions[$class] ?? [], true)) {
            return $response;
        }

        $payload = $response->getData(true);
        if (is_array($payload)) {
            $response->setData($this->access->project($payload));
            // Do not let a CDN/client cache retain promotional flags past expiry.
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
