<?php

namespace App\Http\Controllers\New;

use App\Http\Controllers\Controller;
use App\Http\Controllers\FCMNotificationController;
use App\Models\New\Episode;
use App\Models\New\Season;
use App\Models\New\VideoUrl;
use App\Jobs\ExtractEpisodeThumbnail;
use App\Support\WebpImageUploader;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class EpisodeController extends Controller
{
    public function __construct(
        private readonly WebpImageUploader $imageUploader,
        private readonly FCMNotificationController $fcmNotificationController,
    ) {}

    // Get all episodes of a season
    public function index($seasonId)
    {
        try {

            $season = Season::where('id', $seasonId)->first();

            if (!$season) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Season not found'
                ], 404);
            }

            $episodes = Episode::with('season')->where('season_id', $seasonId)
                ->orderBy('episode_number')
                ->get();
            $episodes->each(function (Episode $episode): void {
                if ($episode->isPayPerView) {
                    $episode->setAttribute('views', 0);
                }
            });

            return response()->json([
                'status' => 'success',
                'data' => $episodes
            ]);

        } catch (\Exception $e) {

            Log::error('Episode index error: ' . $e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to fetch episodes: ' . $e->getMessage()
            ], 500);
        }
    }

    // Create episode
    public function store(Request $request)
    {
        try {

            $validated = $request->validate([
                'season_id' => 'required|string|exists:seasons,id',
                'episode_number' => 'required|integer',
                'isPayPerView' => 'nullable|boolean',
                'amount' => 'nullable|numeric|min:0',
                'ppv_gst_enabled' => 'nullable|boolean',
                'ppv_gst_amount' => 'nullable|numeric|min:0',
                'ppv_platform_fee_enabled' => 'nullable|boolean',
                'ppv_platform_fee_amount' => 'nullable|numeric|min:0',
                'ppv_share_enabled' => 'nullable|boolean',
                'ppv_zostream_share_percent' => 'nullable|numeric|min:0|max:100',
                'ppv_owner_share_percent' => 'nullable|numeric|min:0|max:100',
                'isPremium' => 'nullable|boolean',
                'title' => 'nullable|string',
                'description' => 'nullable|string',
                'thumbnail' => $request->hasFile('thumbnail')
                    ? 'nullable|image|max:10240'
                    : 'nullable|string',
                'image' => 'nullable|image|max:10240',
                'release_date' => 'nullable|date',
                'is_active' => 'nullable|boolean',
                'status' => 'nullable|in:Draft,Published,Scheduled',
                'views' => 'nullable|integer|min:0',
                'url' => 'nullable|string',
                'dash_url' => 'nullable|string',
                'quality' => 'nullable|string',
                'type' => 'nullable|string',
                'notification' => 'nullable|boolean',
                'refresh_latest' => 'nullable|boolean',
            ]);
            app(\App\Services\PpvPricingService::class)->assertValidShareSettings($validated);

            $episodeId = (string) Str::uuid();
            $thumbnail = $this->uploadEpisodeThumbnailImage($request)
                ?? $this->normalizeThumbnail($validated['thumbnail'] ?? null);
            $videoUrl = $validated['url'] ?? $validated['dash_url'] ?? null;

            $episode = Episode::create([
                'id' => $episodeId,
                'amount' => $validated['amount'] ?? 0,
                'ppv_gst_enabled' => $validated['ppv_gst_enabled'] ?? false,
                'ppv_gst_amount' => $validated['ppv_gst_amount'] ?? 0,
                'ppv_platform_fee_enabled' => $validated['ppv_platform_fee_enabled'] ?? false,
                'ppv_platform_fee_amount' => $validated['ppv_platform_fee_amount'] ?? 0,
                'ppv_share_enabled' => $validated['ppv_share_enabled'] ?? false,
                'ppv_zostream_share_percent' => $validated['ppv_zostream_share_percent'] ?? null,
                'ppv_owner_share_percent' => $validated['ppv_owner_share_percent'] ?? null,
                'isPayPerView' => $validated['isPayPerView'] ?? false,
                'isPremium' => $validated['isPremium'] ?? false,
                'season_id' => $validated['season_id'],
                'episode_number' => $validated['episode_number'],
                'title' => $validated['title'] ?? null,
                'description' => $validated['description'] ?? null,
                'thumbnail' => $thumbnail,
                'release_date' => $validated['release_date'] ?? null,
                'is_active' => $validated['is_active'] ?? true,
                'status' => $validated['status'] ?? 'Draft',
                'views' => $validated['views'] ?? 0
            ]);

            $season = Season::where('id', $validated['season_id'])->first();

            if ($episode->status === 'Published') {
                $season?->movie()->update(['updated_at' => now()]);
            }

            if (!empty($videoUrl)) {
                VideoUrl::create([
                    'id' => (string) Str::uuid(),
                    'movie_id' => $season->movie_id,
                    'episode_id' => $episode->id,
                    'quality' => $validated['quality'] ?? 'HD',
                    'type' => $validated['type'] ?? 'DASH',
                    'url' => $videoUrl,
                ]);

                if (empty($thumbnail)) {
                    $this->runEpisodeThumbnailExtraction($episode->id, $videoUrl);
                }
            }

            $this->sendPublishedEpisodeNotification($episode, $request->boolean('notification'));

            return response()->json([
                'status' => 'success',
                'data' => $episode
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {

            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);

        } catch (\Exception $e) {

            Log::error('Episode create error: ' . $e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create episode: ' . $e->getMessage()
            ], 500);
        }
    }

    // Show single episode
    public function show($id)
    {
        try {

            $episode = Episode::with('season.movie')->where('id', $id)->first();

            if (!$episode) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Episode not found'
                ], 404);
            }

            if ($episode->isPayPerView) {
                $episode->setAttribute('views', 0);
            }

            return response()->json([
                'status' => 'success',
                'data' => $episode
            ]);

        } catch (\Exception $e) {

            Log::error('Episode show error: ' . $e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to fetch episode: ' . $e->getMessage()
            ], 500);
        }
    }

    // Update episode
    public function update(Request $request, $id)
    {
        try {

            $episode = Episode::where('id', $id)->first();

            if (!$episode) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Episode not found'
                ], 404);
            }

            $validated = $request->validate([
                'season_id' => 'nullable|string|exists:seasons,id',
                'isPayPerView' => 'nullable|boolean',
                'amount' => 'nullable|numeric|min:0',
                'ppv_gst_enabled' => 'nullable|boolean',
                'ppv_gst_amount' => 'nullable|numeric|min:0',
                'ppv_platform_fee_enabled' => 'nullable|boolean',
                'ppv_platform_fee_amount' => 'nullable|numeric|min:0',
                'ppv_share_enabled' => 'nullable|boolean',
                'ppv_zostream_share_percent' => 'nullable|numeric|min:0|max:100',
                'ppv_owner_share_percent' => 'nullable|numeric|min:0|max:100',
                'episode_number' => 'nullable|integer',
                'title' => 'nullable|string',
                'description' => 'nullable|string',
                'thumbnail' => $request->hasFile('thumbnail')
                    ? 'nullable|image|max:10240'
                    : 'nullable|string',
                'image' => 'nullable|image|max:10240',
                'release_date' => 'nullable|date',
                'is_active' => 'nullable|boolean',
                'status' => 'nullable|in:Draft,Published,Scheduled',
                'isPremium' => 'nullable|boolean',
                'url' => 'nullable|string',
                'dash_url' => 'nullable|string',
                'quality' => 'nullable|string',
                'type' => 'nullable|string',
                'notification' => 'nullable|boolean',
                'refresh_latest' => 'nullable|boolean',
            ]);
            app(\App\Services\PpvPricingService::class)->assertValidShareSettings($validated, $episode);

            $videoUrl = $validated['url'] ?? $validated['dash_url'] ?? null;
            $episodeData = $validated;
            unset($episodeData['url'], $episodeData['dash_url'], $episodeData['quality'], $episodeData['type'], $episodeData['image'], $episodeData['notification'], $episodeData['refresh_latest']);

            $originalThumbnail = $this->normalizeThumbnail($episode->thumbnail);
            $uploadedThumbnail = $this->uploadEpisodeThumbnailImage($request);
            $hasUploadedThumbnail = !empty($uploadedThumbnail);

            if ($hasUploadedThumbnail) {
                $episodeData['thumbnail'] = $uploadedThumbnail;
            }

            if (array_key_exists('thumbnail', $episodeData)) {
                $episodeData['thumbnail'] = $this->normalizeThumbnail($episodeData['thumbnail']);
            }

            $requestThumbnail = $episodeData['thumbnail'] ?? null;
            $hasChangedThumbnailUrl = array_key_exists('thumbnail', $episodeData)
                && !empty($requestThumbnail)
                && $requestThumbnail !== $originalThumbnail;
            $hasManualThumbnail = $hasUploadedThumbnail || $hasChangedThumbnailUrl;

            $episode->update($episodeData);

            if (!empty($videoUrl)) {
                $freshEpisode = $episode->fresh();
                $season = Season::where('id', $freshEpisode->season_id)->first();
                $video = VideoUrl::where('episode_id', $freshEpisode->id)->first();

                if ($season) {
                    $videoData = [
                        'movie_id' => $season->movie_id,
                        'episode_id' => $freshEpisode->id,
                        'quality' => $validated['quality'] ?? $video?->quality ?? 'HD',
                        'type' => $validated['type'] ?? $video?->type ?? 'DASH',
                        'url' => $videoUrl,
                    ];

                    if ($video) {
                        $video->update($videoData);
                    } else {
                        VideoUrl::create(array_merge([
                            'id' => (string) Str::uuid(),
                        ], $videoData));
                    }
                }
            }

            $freshEpisode = $episode->fresh();
            $thumbnailExtractionUrl = $videoUrl;

            if (empty($thumbnailExtractionUrl)) {
                $thumbnailExtractionUrl = VideoUrl::where('episode_id', $freshEpisode->id)->value('url');
            }

            if (!empty($thumbnailExtractionUrl) && !$hasManualThumbnail) {
                $this->runEpisodeThumbnailExtraction($freshEpisode->id, $thumbnailExtractionUrl, true);
            }

            $this->sendPublishedEpisodeNotification($freshEpisode, $request->boolean('notification'));

            if ($request->boolean('refresh_latest')) {
                $freshEpisode->season?->movie()->update(['updated_at' => now()]);
            }

            return response()->json([
                'status' => 'success',
                'data' => $freshEpisode
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {

            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);

        } catch (\Exception $e) {

            Log::error('Episode update error: ' . $e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update episode: ' . $e->getMessage()
            ], 500);
        }
    }

    // Delete episode
    public function destroy($id)
    {
        try {

            $episode = Episode::where('id', $id)->first();

            if (!$episode) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Episode not found'
                ], 404);
            }

            $episode->delete();

            return response()->json([
                'status' => 'success',
                'message' => 'Episode deleted'
            ]);

        } catch (\Exception $e) {

            Log::error('Episode delete error: ' . $e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete episode: ' . $e->getMessage()
            ], 500);
        }
    }

    public function addUrl(Request $request)
    {
        try {

            $validated = $request->validate([
                'movie_id' => 'required|integer|exists:movie,num',
                'episode_id' => 'nullable|string|exists:episodes,id',
                'quality' => 'nullable|string',
                'type' => 'nullable|string',
                'url' => 'required|string'
            ]);

            $video = VideoUrl::create([
                'id' => (string) Str::uuid(),
                'movie_id' => $validated['movie_id'],
                'episode_id' => $validated['episode_id'] ?? null,
                'quality' => $validated['quality'] ?? 'HD',
                'type' => $validated['type'] ?? 'DASH',
                'url' => $validated['url'],
            ]);

            if (!empty($validated['episode_id'])) {
                $this->setEpisodeThumbnailFromMpd($validated['episode_id'], $validated['url']);
            }

            return response()->json([
                'status' => 'success',
                'data' => $video
            ]);

        } catch (ValidationException $e) {

            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);

        } catch (\Exception $e) {

            \Log::error('Add video url error: ' . $e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to add video url'
            ], 500);
        }
    }

    public function updateUrl(Request $request, $id)
    {
        try {

            $video = VideoUrl::where('id', $id)->first();

            if (!$video) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Video not found'
                ], 404);
            }

            $validated = $request->validate([
                'quality' => 'nullable|string',
                'type' => 'nullable|string',
                'url' => 'nullable|string'
            ]);

            $video->update($validated);

            if (!empty($validated['url']) && !empty($video->episode_id)) {
                $this->setEpisodeThumbnailFromMpd($video->episode_id, $validated['url']);
            }

            return response()->json([
                'status' => 'success',
                'data' => $video->fresh()
            ]);

        } catch (\Exception $e) {

            \Log::error('Update video url error: ' . $e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update video url'
            ], 500);
        }
    }

    public function deleteUrl($id)
    {
        try {

            $video = VideoUrl::where('id', $id)->first();

            if (!$video) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Video not found'
                ], 404);
            }

            $video->delete();

            return response()->json([
                'status' => 'success',
                'message' => 'Video url deleted'
            ]);

        } catch (\Exception $e) {

            \Log::error('Delete video url error: ' . $e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete video url'
            ], 500);
        }
    }

    private function normalizeThumbnail(?string $thumbnail): ?string
    {
        if ($thumbnail === null) {
            return null;
        }

        $thumbnail = trim($thumbnail);

        return $thumbnail === '' ? null : $thumbnail;
    }

    private function sendPublishedEpisodeNotification(Episode $episode, bool $shouldNotify): void
    {
        if (!$shouldNotify || $episode->status !== 'Published') {
            return;
        }

        $episode->loadMissing('season.movie');
        $movie = $episode->season?->movie;

        if (!$movie) {
            Log::warning('Episode saved but its notification could not resolve the main movie', [
                'episode_id' => $episode->id,
                'season_id' => $episode->season_id,
            ]);

            return;
        }

        $title = trim($movie->title . ' ' . ($episode->title ?: "Episode {$episode->episode_number}"));
        $notification = $this->fcmNotificationController->sendToTopic(
            topic: 'all',
            title: $title,
            body: 'New episode streaming on Zo Stream',
            image: $episode->thumbnail ?: ($movie->cover_img ?? ''),
            key: $movie->id,
        );

        if (!($notification['success'] ?? false)) {
            Log::warning('Episode saved but push notification delivery failed', [
                'episode_id' => $episode->id,
                'movie_id' => $movie->id,
                'notification_status' => $notification['status'] ?? null,
            ]);
        }
    }

    private function uploadEpisodeThumbnailImage(Request $request): ?string
    {
        $field = $request->hasFile('image') ? 'image' : 'thumbnail';

        if (!$request->hasFile($field) || !$request->file($field)->isValid()) {
            return null;
        }

        return $this->imageUploader->upload($request->file($field), 'thumbnail/episode');
    }

    private function setEpisodeThumbnailFromMpd(string $episodeId, string $url): void
    {
        $episode = Episode::where('id', $episodeId)->first();

        if (!$episode || !empty($episode->thumbnail)) {
            return;
        }

        $this->runEpisodeThumbnailExtraction($episode->id, $url);
    }

    private function runEpisodeThumbnailExtraction(string $episodeId, string $url, bool $replaceExisting = false): void
    {
        try {
            ExtractEpisodeThumbnail::dispatchAfterResponse($episodeId, $url, $replaceExisting);
        } catch (\Throwable $e) {
            Log::warning('Episode thumbnail extraction failed', [
                'episode_id' => $episodeId,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
