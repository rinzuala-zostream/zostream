<?php

namespace App\Http\Controllers\New;

use App\Http\Controllers\Controller;
use App\Models\New\Season;
use App\Models\MovieModel;
use App\Services\PpvPricingService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;

class SeasonController extends Controller
{
    // Search seasons by movie title
    public function searchByMovieTitle(Request $request)
    {
        try {
            $validated = $request->validate([
                'q' => 'nullable|string',
                'limit' => 'nullable|integer|min:1|max:50',
            ]);

            $query = trim($validated['q'] ?? '');
            $limit = $validated['limit'] ?? 20;

            $moviesQuery = MovieModel::query()
                ->select(['num', 'id', 'title', 'poster', 'genre', 'status'])
                ->whereHas('seasons')
                ->with([
                    'seasons' => function ($seasonQuery) {
                        $seasonQuery
                            ->orderBy('season_number')
                            ->with([
                                'episodes' => function ($episodeQuery) {
                                    $episodeQuery->orderBy('episode_number');
                                }
                            ]);
                    }
                ]);

            if ($query !== '') {
                $moviesQuery->where('title', 'LIKE', "%{$query}%")
                    ->orderBy('title');
            } else {
                $moviesQuery->latest('num');
            }

            $movies = $moviesQuery
                ->limit($limit)
                ->get();

            return response()->json([
                'status' => 'success',
                'query' => $query,
                'count' => $movies->count(),
                'data' => $movies
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            Log::error('Season search by movie title error: ' . $e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to search seasons: ' . $e->getMessage()
            ], 500);
        }
    }

    // Get all seasons of a movie
    // Get all seasons of a movie
    public function index(Request $request, $movieId)
    {
        try {
            $isAdmin = $request->hasHeader('admin');

            $seasonsQuery = Season::with([
                'episodes' => function ($q) use ($isAdmin) {
                    if (!$isAdmin) {
                        $q->where('status', 'Published');
                    }

                    $q->orderBy('episode_number');
                }
            ])
                ->where('movie_id', $movieId);

            if (!$isAdmin) {
                $seasonsQuery->where('status', 'Published');
            }

            $seasons = $seasonsQuery
                ->orderBy('season_number')
                ->get();

            $seasons->each(function (Season $season): void {
                if ($season->isPayPerView) {
                    $season->setAttribute('views', 0);
                }
                $season->episodes->each(function ($episode): void {
                    if ($episode->isPayPerView) {
                        $episode->setAttribute('views', 0);
                    }
                });
            });

            return response()->json([
                'status' => 'success',
                'data' => $seasons
            ]);

        } catch (\Exception $e) {
            Log::error('Season index error: ' . $e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to fetch seasons: ' . $e->getMessage()
            ], 500);
        }
    }

    // Create season
    public function store(Request $request)
    {
        try {

            $validated = $request->validate([
                'movie_id' => 'required|integer',
                'isPayPerView' => 'nullable|boolean',
                'amount' => 'nullable|numeric|min:0',
                'ppv_gst_enabled' => 'nullable|boolean',
                'ppv_gst_amount' => 'nullable|numeric|min:0',
                'ppv_platform_fee_enabled' => 'nullable|boolean',
                'ppv_platform_fee_amount' => 'nullable|numeric|min:0',
                'ppv_share_enabled' => 'nullable|boolean',
                'ppv_zostream_share_percent' => 'nullable|numeric|min:0|max:100',
                'ppv_owner_share_percent' => 'nullable|numeric|min:0|max:100',
                'season_number' => 'required|integer',
                'title' => 'nullable|string',
                'description' => 'nullable|string',
                'poster' => 'nullable|string',
                'release_date' => 'nullable|date',
                'status' => 'nullable|string|in:Draft,Published,Scheduled'
            ]);
            app(PpvPricingService::class)->assertValidShareSettings($validated);

            $season = Season::create([
                'id' => (string) Str::uuid(),
                'movie_id' => $validated['movie_id'],
                'isPayPerView' => $validated['isPayPerView'] ?? false,
                'amount' => $validated['amount'] ?? 0,
                'ppv_gst_enabled' => $validated['ppv_gst_enabled'] ?? false,
                'ppv_gst_amount' => $validated['ppv_gst_amount'] ?? 0,
                'ppv_platform_fee_enabled' => $validated['ppv_platform_fee_enabled'] ?? false,
                'ppv_platform_fee_amount' => $validated['ppv_platform_fee_amount'] ?? 0,
                'ppv_share_enabled' => $validated['ppv_share_enabled'] ?? false,
                'ppv_zostream_share_percent' => $validated['ppv_zostream_share_percent'] ?? null,
                'ppv_owner_share_percent' => $validated['ppv_owner_share_percent'] ?? null,
                'season_number' => $validated['season_number'],
                'title' => $validated['title'] ?? null,
                'description' => $validated['description'] ?? null,
                'poster' => $validated['poster'] ?? null,
                'release_date' => $validated['release_date'] ?? null,
                'status' => $validated['status'] ?? null
            ]);

            return response()->json([
                'status' => 'success',
                'data' => $season
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {

            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);

        } catch (\Exception $e) {

            Log::error('Season create error: ' . $e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create season' . $e->getMessage()
            ], 500);
        }
    }

    // Show season
    public function show($id)
    {
        try {

            $season = Season::where('id', $id)
                ->with(['episodes', 'movie'])
                ->first();

            if (!$season) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Season not found'
                ], 404);
            }

            if ($season->isPayPerView) {
                $season->setAttribute('views', 0);
            }
            $season->episodes->each(function ($episode): void {
                if ($episode->isPayPerView) {
                    $episode->setAttribute('views', 0);
                }
            });

            return response()->json([
                'status' => 'success',
                'data' => $season
            ]);

        } catch (\Exception $e) {

            Log::error('Season show error: ' . $e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to fetch season' . $e->getMessage()
            ], 500);
        }
    }

    // Update season
    public function update(Request $request, $id)
    {
        try {

            $season = Season::where('id', $id)->first();

            if (!$season) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Season not found'
                ], 404);
            }

            $validated = $request->validate([
                'season_number' => 'sometimes|required|integer',
                'amount' => 'sometimes|nullable|numeric|min:0',
                'title' => 'sometimes|nullable|string',
                'isPayPerView' => 'sometimes|nullable|boolean',
                'description' => 'sometimes|nullable|string',
                'poster' => 'sometimes|nullable|string',
                'release_date' => 'sometimes|nullable|date',
                'status' => 'sometimes|nullable|string|in:Draft,Published,Scheduled',
                'ppv_gst_enabled' => 'sometimes|nullable|boolean',
                'ppv_gst_amount' => 'sometimes|nullable|numeric|min:0',
                'ppv_platform_fee_enabled' => 'sometimes|nullable|boolean',
                'ppv_platform_fee_amount' => 'sometimes|nullable|numeric|min:0',
                'ppv_share_enabled' => 'sometimes|nullable|boolean',
                'ppv_zostream_share_percent' => 'sometimes|nullable|numeric|min:0|max:100',
                'ppv_owner_share_percent' => 'sometimes|nullable|numeric|min:0|max:100',
            ]);
            app(PpvPricingService::class)->assertValidShareSettings($validated, $season);

            $season->update($validated);

            return response()->json([
                'status' => 'success',
                'data' => $season
            ]);

        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {

            Log::error('Season update error: ' . $e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update season' . $e->getMessage()
            ], 500);
        }
    }

    // Delete season
    public function destroy($id)
    {
        try {

            $season = Season::where('id', $id)->first();

            if (!$season) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Season not found'
                ], 404);
            }

            $season->delete();

            return response()->json([
                'status' => 'success',
                'message' => 'Season deleted'
            ]);

        } catch (\Exception $e) {

            Log::error('Season delete error: ' . $e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete season' . $e->getMessage()
            ], 500);
        }
    }
}
