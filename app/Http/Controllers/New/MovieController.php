<?php

namespace App\Http\Controllers\New;

use App\Http\Controllers\Controller;
use App\Http\Controllers\FCMNotificationController;
use App\Models\New\Episode;
use App\Models\New\PaymentHistory;
use App\Models\New\Subscription;
use App\Models\New\VideoUrl;
use App\Support\WebpImageUploader;
use App\Support\MpdDurationExtractor;
use App\Support\Catalog\PublicMovieCatalogCache;
use App\Support\Catalog\MovieCatalogRevision;
use App\Services\PpvPricingService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use App\Models\MovieModel;
use App\Models\Trailer;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Http\UploadedFile;
use Exception;

class MovieController extends Controller
{
    private const OPTIMIZED_COVER_MAX_BYTES = 10 * 1024;
    private const OPTIMIZED_POSTER_MAX_BYTES = 10 * 1024;

    public function __construct(
        private readonly WebpImageUploader $imageUploader,
        private readonly MpdDurationExtractor $mpdDurationExtractor,
        private readonly FCMNotificationController $fcmNotificationController,
    ) {
    }

    /**
     * 📋 List all movies with pagination
     */
    public function index(Request $request)
    {
        try {
            $validated = $request->validate([
                'page' => 'nullable|integer|min:1',
                'per_page' => 'nullable|integer|min:1|max:100',
                'q' => 'nullable|string|max:180',
                'status' => 'nullable|string|in:Published,Draft,Scheduled',
                'sort_by' => 'nullable|string|in:num,title,views,create_date,release_on',
                'sort_dir' => 'nullable|string|in:asc,desc',
            ]);

            $query = MovieModel::query();
            $search = trim((string) ($validated['q'] ?? ''));

            if ($search !== '') {
                $query->where(function ($movieQuery) use ($search) {
                    $movieQuery
                        ->where('title', 'like', "%{$search}%")
                        ->orWhere('id', 'like', "%{$search}%")
                        ->orWhere('director', 'like', "%{$search}%")
                        ->orWhere('genre', 'like', "%{$search}%");

                    if (ctype_digit($search)) {
                        $movieQuery->orWhere('num', (int) $search);
                    }
                });
            }

            if (!empty($validated['status'])) {
                $query->where('status', $validated['status']);
            }

            $sortBy = $validated['sort_by'] ?? 'create_date';
            $sortDir = $validated['sort_dir'] ?? 'desc';
            $perPage = (int) ($validated['per_page'] ?? 15);
            $movies = $query
                ->orderBy($sortBy, $sortDir)
                ->orderBy('num', 'desc')
                ->paginate($perPage)
                ->withQueryString();

            return response()->json([
                'status' => 'success',
                'data' => $movies
            ]);
        } catch (Exception $e) {
            Log::error('Movie index error', ['error' => $e->getMessage()]);
            return $this->errorResponse('Failed to fetch movies', $e);
        }
    }

    /**
     * Public V4 catalog listing. Only published and enabled titles are visible,
     * and playback links are never included in list responses.
     */
    public function publicCatalogIndex(Request $request)
    {
        $validated = $request->validate([
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
            'q' => 'nullable|string|max:180',
            // Accepted for compatibility; public responses always show published content.
            'status' => 'nullable|string|in:Published,Draft,Scheduled',
            'sort_by' => 'nullable|string|in:num,title,views,create_date,release_on',
            'sort_dir' => 'nullable|string|in:asc,desc',
        ]);

        $query = MovieModel::query()
            ->with(['trailerRecords:id,movie_id,url'])
            ->where('status', 'Published')
            ->where('isEnable', 1);
        $search = trim((string) ($validated['q'] ?? ''));

        if ($search !== '') {
            $query->where(function ($movieQuery) use ($search): void {
                $movieQuery
                    ->where('title', 'like', "%{$search}%")
                    ->orWhere('id', 'like', "%{$search}%")
                    ->orWhere('director', 'like', "%{$search}%")
                    ->orWhere('genre', 'like', "%{$search}%");

                if (ctype_digit($search)) {
                    $movieQuery->orWhere('num', (int) $search);
                }
            });
        }

        $sortBy = $validated['sort_by'] ?? 'create_date';
        $sortDir = $validated['sort_dir'] ?? 'desc';
        $movies = $query
            ->orderBy($sortBy, $sortDir)
            ->orderBy('num', 'desc')
            ->paginate((int) ($validated['per_page'] ?? 15))
            ->withQueryString();

        $movies->getCollection()->transform(
            fn ($movie) => $this->transformMovie($movie)
        );

        return response()->json([
            'status' => 'success',
            'data' => $movies,
        ]);
    }

    /** V4 public latest shelf; omit restricted links and unpublished content. */
    public function publicLatestUpdates(Request $request)
    {
        $validated = $request->validate([
            'per_page' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1',
        ]);

        $movies = MovieModel::query()
            ->with(['trailerRecords:id,movie_id,url'])
            ->leftJoin('seasons', 'seasons.movie_id', '=', 'movie.num')
            ->leftJoin('episodes', 'episodes.season_id', '=', 'seasons.id')
            ->where('movie.status', 'Published')
            ->where('movie.isEnable', 1)
            ->select('movie.*')
            ->selectRaw('
                GREATEST(
                    movie.created_at,
                    COALESCE(MAX(seasons.created_at), movie.created_at),
                    COALESCE(MAX(episodes.created_at), movie.created_at)
                ) as latest_created_at
            ')
            ->groupBy('movie.num')
            ->orderByDesc('latest_created_at')
            ->paginate((int) ($validated['per_page'] ?? 10))
            ->withQueryString();

        $movies->getCollection()->transform(
            fn ($movie) => $this->transformMovie($movie)
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Latest updates fetched successfully',
            'data' => $movies->items(),
            'pagination' => [
                'current_page' => $movies->currentPage(),
                'per_page' => $movies->perPage(),
                'total' => $movies->total(),
                'last_page' => $movies->lastPage(),
                'next_page_url' => $movies->nextPageUrl(),
            ],
        ]);
    }

    /**
     * Search the complete movie catalogue for admin relationship pickers.
     */
    public function searchForAdmin(Request $request)
    {
        $validated = $request->validate([
            'q' => 'required|string|min:1|max:180',
            'limit' => 'nullable|integer|min:1|max:50',
            'per_page' => 'nullable|integer|min:1|max:50',
            'page' => 'nullable|integer|min:1',
            'lookup' => 'nullable|boolean',
        ]);

        $query = trim($validated['q']);
        $perPage = $validated['per_page'] ?? $validated['limit'] ?? 20;
        $page = $validated['page'] ?? 1;

        $builder = MovieModel::query()
            ->select([
                'num',
                'id',
                'title',
                'description',
                'director',
                'duration',
                'cover_img',
                'opt_cover_url',
                'poster',
                'opt_poster_url',
                'genre',
                'release_on',
                'status',
                'isSeason',
            ])
            ->where(function ($movieQuery) use ($query) {
                $movieQuery
                    ->where('title', 'like', "%{$query}%")
                    ->orWhere('id', 'like', "%{$query}%")
                    ->orWhere('director', 'like', "%{$query}%")
                    ->orWhere('genre', 'like', "%{$query}%")
                    ->orWhere('description', 'like', "%{$query}%");

                if (ctype_digit($query)) {
                    $movieQuery->orWhere('num', (int) $query);
                }
            })
            ->orderByRaw('CASE WHEN title = ? THEN 0 WHEN title LIKE ? THEN 1 ELSE 2 END', [
                $query,
                "{$query}%",
            ])
            ->orderBy('title');
        $lookup = $request->boolean('lookup');
        $movies = $lookup
            ? $builder->select(['num', 'id', 'title', 'director', 'genre', 'status', 'isSeason'])->simplePaginate($perPage, ['*'], 'page', $page)
            : $builder->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'status' => 'success',
            'query' => $query,
            ...($lookup ? [] : ['count' => $movies->total()]),
            'data' => $movies->items(),
            'pagination' => [
                'current_page' => $movies->currentPage(),
                'per_page' => $movies->perPage(),
                ...($lookup ? [] : ['total' => $movies->total(), 'last_page' => $movies->lastPage()]),
                'has_more' => $movies->hasMorePages(),
                'next_page_url' => $movies->nextPageUrl(),
            ],
        ]);
    }

    /**
     * Create a movie. Uploaded movie artwork is always stored as WebP
     * and is limited to 500 KiB per image after processing.
     */
    public function store(Request $request)
    {
        try {
            $validated = $request->validate($this->movieRules($request, true));
            $movieData = $this->prepareMovieData($request, $validated);
            app(PpvPricingService::class)->assertValidShareSettings($movieData);
            $movieData['id'] = Str::random(10);
            $movieData['create_date'] = !empty($movieData['create_date'])
                ? Carbon::parse($movieData['create_date'])->toDateString()
                : now()->toDateString();
            if (($movieData['status'] ?? 'Draft') === 'Published') {
                $movieData['updated_at'] = now();
            }

            if (empty($movieData['duration'])) {
                foreach ([$movieData['dash_url'] ?? null, $movieData['url'] ?? null] as $mpdSource) {
                    $extractedDuration = $this->mpdDurationExtractor->extract($mpdSource);

                    if ($extractedDuration !== null) {
                        $movieData['duration'] = $extractedDuration;
                        break;
                    }
                }
            }

            if (!empty($movieData['release_on'])) {
                $movieData['release_on'] = Carbon::parse($movieData['release_on'])->toDateString();
            }

            $movie = MovieModel::create($movieData);

            if ($request->boolean('notification', true) && $movie->status === 'Published') {
                $notification = $this->fcmNotificationController->sendToTopic(
                    topic: 'all',
                    title: $movie->title,
                    body: 'Streaming on Zo Stream',
                    image: $movie->cover_img ?? '',
                    key: $movie->id,
                );

                if (!($notification['success'] ?? false)) {
                    Log::warning('Movie created but push notification delivery failed', [
                        'movie_id' => $movie->id,
                        'notification_status' => $notification['status'] ?? null,
                    ]);
                }
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Movie inserted successfully',
                'data' => $movie,
            ], 201);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], 422);
        } catch (Exception $e) {
            Log::error('Movie create error', ['error' => $e->getMessage()]);

            return $this->errorResponse('Failed to create movie', $e);
        }
    }

    /**
     * Update a movie and process newly uploaded movie artwork.
     */
    public function update(Request $request, $id)
    {
        try {
            $movie = MovieModel::where('id', $id)->first();

            if (!$movie) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Movie not found',
                ], 404);
            }

            $validated = $request->validate($this->movieRules($request));
            $movieData = $this->prepareMovieData($request, $validated);
            app(PpvPricingService::class)->assertValidShareSettings($movieData, $movie);

            $sourceChanged = false;
            foreach (['dash_url', 'url'] as $field) {
                if (array_key_exists($field, $movieData) && trim((string) $this->decryptAdminLink($movieData[$field])) !== trim((string) $this->decryptAdminLink($movie->$field))) $sourceChanged = true;
            }
            $durationCleared = array_key_exists('duration', $movieData) && empty($movieData['duration']) && !empty($movie->duration);
            if (empty($movieData['duration']) && ($sourceChanged || $durationCleared)) {
                $sources = [
                    $movieData['dash_url'] ?? $movie->dash_url,
                    $movieData['url'] ?? $movie->url,
                ];

                foreach (array_unique(array_filter($sources)) as $mpdSource) {
                    $extractedDuration = $this->mpdDurationExtractor->extract($mpdSource);

                    if ($extractedDuration !== null) {
                        $movieData['duration'] = $extractedDuration;
                        break;
                    }
                }
            }

            foreach (['create_date', 'release_on'] as $dateField) {
                if (!array_key_exists($dateField, $movieData)) {
                    continue;
                }

                $movieData[$dateField] = !empty($movieData[$dateField])
                    ? Carbon::parse($movieData[$dateField])->toDateString()
                    : null;
            }

            if ($request->boolean('refresh_latest')) {
                $movieData['updated_at'] = now();
            }

            $movie->update($movieData);
            $freshMovie = $movie->fresh();

            if ($request->boolean('notification') && $freshMovie->status === 'Published') {
                $notification = $this->fcmNotificationController->sendToTopic(
                    topic: 'all',
                    title: $freshMovie->title,
                    body: 'Streaming on Zo Stream',
                    image: $freshMovie->cover_img ?? '',
                    key: $freshMovie->id,
                );

                if (!($notification['success'] ?? false)) {
                    Log::warning('Movie updated but push notification delivery failed', [
                        'movie_id' => $freshMovie->id,
                        'notification_status' => $notification['status'] ?? null,
                    ]);
                }
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Movie updated successfully',
                'data' => $freshMovie,
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], 422);
        } catch (Exception $e) {
            Log::error('Movie update error', [
                'id' => $id,
                'error' => $e->getMessage(),
            ]);

            return $this->errorResponse('Failed to update movie', $e);
        }
    }

    /**
     * Update only the trailer linked to a main movie record.
     */
    public function updateTrailer(Request $request, string $id)
    {
        $validated = $request->validate([
            'trailer' => ['required_without:trailers', 'string', 'url:http,https', 'max:4096'],
            'trailers' => ['required_without:trailer', 'array', 'min:1', 'max:20'],
            'trailers.*' => ['required', 'string', 'url:http,https', 'max:4096'],
        ]);

        $movie = MovieModel::where('id', $id)->first();

        if (!$movie) {
            return response()->json([
                'status' => 'error',
                'message' => 'Movie not found',
            ], 404);
        }

        $urls = collect($validated['trailers'] ?? [$validated['trailer']])
            ->map(fn (string $url): string => trim($url))
            ->unique()
            ->values();

        \DB::transaction(function () use ($movie, $urls): void {
            MovieCatalogRevision::bumpIfAvailable();
            $movie->trailerRecords()->delete();
            $trailers = $urls->map(fn (string $url): array => [
                'url' => $url,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $movie->trailerRecords()->createMany($trailers->all());
            MovieCatalogRevision::bumpIfAvailable();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Trailer saved successfully',
            'data' => [
                'movie_id' => $movie->id,
                'title' => $movie->title,
                'trailer' => $urls->first(),
                'trailers' => $urls->all(),
            ],
        ]);
    }

    /**
     * Convert an existing R2 cover or poster into WebP beside the original
     * object, while leaving the original artwork untouched.
     */
    public function optimizeImage(Request $request, string $id)
    {
        $validated = $request->validate([
            'field' => 'required|string|in:cover,poster',
        ]);

        $movie = MovieModel::where('id', $id)->first();
        if (!$movie) {
            return response()->json(['status' => 'error', 'message' => 'Movie not found.'], 404);
        }

        $sourceColumn = $validated['field'] === 'cover' ? 'cover_img' : 'poster';
        $optimizedColumn = $validated['field'] === 'cover' ? 'opt_cover_url' : 'opt_poster_url';
        $sourceUrl = trim((string) $movie->{$sourceColumn});

        if ($sourceUrl === '') {
            return response()->json([
                'status' => 'error',
                'message' => 'Save an original image URL before optimizing it.',
            ], 422);
        }

        try {
            $optimizedUrl = $this->convertR2ImageToWebp(
                $sourceUrl,
                $this->optimizedImageByteLimit($validated['field']),
            );

            $movie->update([$optimizedColumn => $optimizedUrl]);

            return response()->json([
                'status' => 'success',
                'message' => 'Optimized WebP image created.',
                'data' => [
                    'field' => $validated['field'],
                    'url' => $optimizedUrl,
                ],
            ]);
        } catch (\Throwable $exception) {
            Log::warning('Movie image optimization failed', [
                'movie_id' => $movie->id,
                'field' => $validated['field'],
                'error' => $exception->getMessage(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Could not optimize this image. Ensure it is an image stored on the configured CDN.',
            ], 422);
        }
    }

    /**
     * Optimize a pasted R2/CDN URL before a movie exists. The URL must still
     * belong to this application's configured public R2 base URL.
     */
    public function optimizeImageUrl(Request $request)
    {
        $validated = $request->validate([
            'source_url' => 'required|string|max:2048',
            'field' => 'required|string|in:cover,poster',
        ]);

        try {
            $optimizedUrl = $this->convertR2ImageToWebp(
                $validated['source_url'],
                $this->optimizedImageByteLimit($validated['field']),
            );

            return response()->json([
                'status' => 'success',
                'message' => 'Optimized WebP image created.',
                'data' => [
                    'field' => $validated['field'],
                    'url' => $optimizedUrl,
                ],
            ]);
        } catch (\Throwable $exception) {
            Log::warning('Movie image URL optimization failed', [
                'field' => $validated['field'],
                'error' => $exception->getMessage(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Could not optimize this image. Ensure it is an image stored on the configured CDN.',
            ], 422);
        }
    }

    /**
     * Delete a movie by its public string ID. Related seasons, episodes and
     * video URLs are removed by the database's configured cascade rules.
     */
    public function destroy(string $id)
    {
        try {
            $movie = MovieModel::where('id', $id)->first();

            if (!$movie) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Movie not found',
                ], 404);
            }

            $movie->delete();

            return response()->json([
                'status' => 'success',
                'message' => 'Movie deleted successfully',
            ]);
        } catch (Exception $e) {
            Log::error('Movie delete error', [
                'id' => $id,
                'error' => $e->getMessage(),
            ]);

            return $this->errorResponse('Failed to delete movie', $e);
        }
    }

    private function movieRules(Request $request, bool $creating = false): array
    {
        $imageOrUrl = static fn(string $field): array => $request->hasFile($field)
            ? ['nullable', 'image', 'max:10240']
            : ['nullable', 'string'];

        return [
            'title' => [$creating ? 'required' : 'nullable', 'string', 'max:255'],
            'description' => 'nullable|string',
            'genre' => 'nullable|string',
            'age_rating' => 'nullable|string',
            'director' => 'nullable|string',
            'duration' => 'nullable|string',
            'release_on' => 'nullable|string',
            'cover' => $imageOrUrl('cover'),
            'cover_img' => $imageOrUrl('cover_img'),
            'poster' => $imageOrUrl('poster'),
            'opt_cover_url' => 'nullable|string|max:2048',
            'opt_poster_url' => 'nullable|string|max:2048',
            'title_img' => $imageOrUrl('title_img'),
            'hero_img' => $imageOrUrl('hero_img'),
            'url' => 'nullable|string',
            'dash_url' => 'nullable|string',
            'hls_url' => 'nullable|string',
            'subtitle' => 'nullable|string',
            'token' => 'nullable|string',
            'views' => 'nullable|integer|min:0',
            'status' => 'nullable|string|in:Published,Draft,Scheduled',
            'create_date' => 'nullable|string',
            'ppv_amount' => 'nullable|numeric|min:0',
            'ppv_gst_enabled' => 'nullable|boolean',
            'ppv_gst_amount' => 'nullable|numeric|min:0',
            'ppv_platform_fee_enabled' => 'nullable|boolean',
            'ppv_platform_fee_amount' => 'nullable|numeric|min:0',
            'ppv_share_enabled' => 'nullable|boolean',
            'ppv_zostream_share_percent' => 'nullable|numeric|min:0|max:100',
            'ppv_owner_share_percent' => 'nullable|numeric|min:0|max:100',
            'isProtected' => 'nullable|boolean',
            'isBollywood' => 'nullable|boolean',
            'isCompleted' => 'nullable|boolean',
            'isDocumentary' => 'nullable|boolean',
            'isAgeRestricted' => 'nullable|boolean',
            'isDubbed' => 'nullable|boolean',
            'isEnable' => 'nullable|boolean',
            'isHollywood' => 'nullable|boolean',
            'isKorean' => 'nullable|boolean',
            'isMizo' => 'nullable|boolean',
            'isPayPerView' => 'nullable|boolean',
            'isPremium' => 'nullable|boolean',
            'isSeason' => 'nullable|boolean',
            'isSubtitle' => 'nullable|boolean',
            'isChildMode' => 'nullable|boolean',
            'refresh_latest' => 'nullable|boolean',
        ];
    }

    private function r2PathFromPublicUrl(string $url): string
    {
        $publicUrl = rtrim((string) config('filesystems.disks.r2.url'), '/');
        $source = parse_url($url);
        $public = parse_url($publicUrl);

        if (
            !is_array($source) || !is_array($public)
            || ($source['scheme'] ?? '') !== ($public['scheme'] ?? '')
            || strtolower((string) ($source['host'] ?? '')) !== strtolower((string) ($public['host'] ?? ''))
        ) {
            throw new \RuntimeException('Only images on the configured CDN can be optimized.');
        }

        $prefix = trim((string) ($public['path'] ?? ''), '/');
        $path = ltrim((string) ($source['path'] ?? ''), '/');
        if ($prefix !== '') {
            if (!str_starts_with($path, $prefix . '/')) {
                throw new \RuntimeException('The image URL is outside the configured CDN path.');
            }
            $path = substr($path, strlen($prefix) + 1);
        }

        $path = rawurldecode($path);
        if ($path === '' || str_contains($path, '..')) {
            throw new \RuntimeException('The image path is invalid.');
        }

        return $path;
    }

    private function convertR2ImageToWebp(string $sourceUrl, int $maxBytes): string
    {
        $sourcePath = $this->r2PathFromPublicUrl($sourceUrl);
        $targetPath = $this->optimizedWebpPath($sourcePath);

        if ($sourcePath === $targetPath) {
            return $this->imageUploader->publicUrl($sourcePath);
        }

        $contents = Storage::disk('r2')->get($sourcePath);
        $tempDir = storage_path('app/temp/movie-image-optimization');
        if (!is_dir($tempDir) && !@mkdir($tempDir, 0755, true) && !is_dir($tempDir)) {
            throw new \RuntimeException('Unable to create the image conversion directory.');
        }

        $tempPath = tempnam($tempDir, 'movie-image-');
        if ($tempPath === false) {
            throw new \RuntimeException('Unable to create a temporary image file.');
        }

        try {
            file_put_contents($tempPath, $contents);
            $uploadedFile = new UploadedFile(
                $tempPath,
                basename($sourcePath),
                (new \finfo(FILEINFO_MIME_TYPE))->file($tempPath) ?: null,
                null,
                true,
            );

            return $this->imageUploader->uploadToPath($uploadedFile, $targetPath, $maxBytes);
        } finally {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    private function optimizedImageByteLimit(string $field): int
    {
        return $field === 'cover'
            ? self::OPTIMIZED_COVER_MAX_BYTES
            : self::OPTIMIZED_POSTER_MAX_BYTES;
    }

    private function optimizedWebpPath(string $sourcePath): string
    {
        $extension = strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION));
        $filename = pathinfo($sourcePath, PATHINFO_FILENAME);
        $directory = trim(pathinfo($sourcePath, PATHINFO_DIRNAME), '.');

        $target = $filename . ($extension === 'webp' ? '.optimized' : '') . '.webp';

        return $directory === '' ? $target : $directory . '/' . $target;
    }

    private function prepareMovieData(Request $request, array $validated): array
    {
        $movieData = $validated;

        if ($request->hasFile('poster')) {
            $movieData['poster'] = $this->imageUploader->upload(
                $request->file('poster'),
                'thumbnail/movie/poster'
            );
        }

        foreach (['hero_img' => 'hero', 'title_img' => 'title'] as $field => $directory) {
            if ($request->hasFile($field)) {
                $movieData[$field] = $this->imageUploader->upload(
                    $request->file($field),
                    'thumbnail/movie/' . $directory
                );
            }
        }

        $coverField = $request->hasFile('cover_img') ? 'cover_img' : 'cover';

        if ($request->hasFile($coverField)) {
            $movieData['cover_img'] = $this->imageUploader->upload(
                $request->file($coverField),
                'thumbnail/movie/cover'
            );
        } elseif (array_key_exists('cover', $validated)) {
            $movieData['cover_img'] = $validated['cover'];
        }

        unset($movieData['cover'], $movieData['refresh_latest']);

        return $movieData;
    }

    /**
     * 🎞️ Get movie by ID (without URLs)
     */
    public function getById(Request $request, $id)
    {
        try {
            $type = strtolower($request->query('type', 'movie') ?? 'movie');

            if ($type === 'episode') {
                $movie = Episode::with('season')
                    ->where(function ($query) use ($id): void {
                        $query->where('id', $id);
                        if (is_numeric($id)) {
                            $query->orWhere('num', (int) $id);
                        }
                    })
                    ->first();

                if (!$movie) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Episode not found'
                    ], 404);
                }

                $data = $movie->toArray();
                $data['ppv_amount'] = $data['amount'] ?? 0;
                unset($data['amount']);

            } else {
                $movie = MovieModel::with('trailerRecords')->where('id', $id)->first();

                if (!$movie) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Movie not found'
                    ], 404);
                }

                $data = $movie->toArray();
                $data['trailers'] = $movie->trailerRecords->pluck('url')->values()->all();
                $data['trailer'] = $data['trailers'][0] ?? null;
                unset($data['trailer_records']);
            }

            return response()->json($data);
        } catch (Exception $e) {
            Log::error('Movie getById error', [
                'id' => $id,
                'error' => $e->getMessage()
            ]);

            return $this->errorResponse('Failed to fetch movie details', $e);
        }
    }

    /**
     * 🔗 Get only movie links (URLs)
     */
    public function getLink(Request $request, $id)
    {
        try {
            $type = strtolower($request->query('type', 'movie'));

            if (!in_array($type, ['movie', 'episode'], true)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Invalid type. Allowed: movie, episode'
                ], 422);
            }

            if ($type === 'episode') {
                $episode = Episode::with('season')
                    ->where('id', $id)
                    ->first();

                if (!$episode) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Episode not found'
                    ], 404);
                }

                $urls = VideoUrl::where('episode_id', $id)->get();

                if ($urls->isEmpty()) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'No video URLs found for this episode'
                    ], 404);
                }

                $links = $urls
                    ->filter(fn($item) => !empty($item->url))
                    ->map(function ($item) {
                        return [
                            'id' => $item->id,
                            'quality' => $item->quality,
                            'type' => $item->type,
                            'url' => $item->url,
                        ];
                    })
                    ->values();

                return response()->json([
                    'status' => 'success',
                    'type' => 'episode',
                    'movie_id' => $episode->season?->movie_id,
                    'episode_id' => $episode->id,
                    'title' => $episode->title,
                    'links' => $links
                ]);
            }

            $movie = MovieModel::with('trailerRecords')->select(['num', 'title', 'url', 'dash_url', 'hls_url'])
                ->where('id', $id)
                ->first();

            if (!$movie) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Movie not found'
                ], 404);
            }

            $links = array_filter([
                'url' => $movie->url,
                'hls_url' => $movie->hls_url,
                'dash_url' => $movie->dash_url,
                'trailer' => $movie->trailerRecords->first()?->url,
                'trailers' => $movie->trailerRecords->pluck('url')->all(),
            ], fn($value) => $value !== null && $value !== '');

            if (empty($links)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'No video links found for this movie'
                ], 404);
            }

            return response()->json([
                'status' => 'success',
                'type' => 'movie',
                'movie_id' => $movie->num,
                'title' => $movie->title,
                'links' => $links
            ]);
        } catch (\Exception $e) {
            \Log::error('Movie getLink error', [
                'id' => $id,
                'type' => $request->query('type', 'movie'),
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to fetch movie links',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get one PPV payable content item.
     *
     * type=movie:
     *   movie_id = movie.id
     *
     * type=episode:
     *   movie_id = episode.id
     *   Response includes current season so clients can rent either episode or season.
     *
     * subscriptionId is optional and applies the plan feature ppv_discount.
     */
    public function getPayPerViewContent(Request $request)
    {
        try {
            $request->merge([
                'type' => strtolower((string) $request->query('type')),
            ]);

            $validated = $request->validate([
                'type' => 'required|string|in:movie,episode',
                'movie_id' => 'required|string',
                'subscriptionId' => 'nullable|string',
            ]);

            $type = strtolower($validated['type']);
            $isV4Quote = $request->attributes->has('v4_authenticated_user_id');
            $discountUserId = $request->attributes->get('v4_authenticated_user_id');
            $discountPercent = $this->getPpvDiscountPercent(
                $validated['subscriptionId'] ?? null,
                is_string($discountUserId) ? $discountUserId : null,
                $isV4Quote
            );

            if ($type === 'movie') {
                return $this->getPayPerViewMovieContent($validated['movie_id'], $discountPercent);
            }

            return $this->getPayPerViewEpisodeContent($validated['movie_id'], $discountPercent);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (Exception $e) {
            Log::error('Movie getPayPerViewContent error', [
                'query' => $request->query(),
                'error' => $e->getMessage()
            ]);

            return $this->errorResponse('Failed to fetch pay per view content', $e);
        }
    }

    /**
     * Check whether a PPV movie or episode is currently rented.
     *
     * Required query params:
     *   type = movie|episode
     *   movie_id = movie.id or episode.id based on type
     *   user_id = renter user id
     *
     * Optional:
     *   device_type = match rentals for a specific device type
     */
    public function checkPayPerViewRental(Request $request)
    {
        try {

            $validated = $request->validate([
                'type' => 'required|string|in:movie,episode',
                'content_id' => 'required|string',
                'season_id' => 'nullable|string',
                'user_id' => 'required|string',
                'device_type' => 'nullable|string',
            ]);

            $type = $validated['type'];
            $contentId = $validated['content_id'];
            $userId = $validated['user_id'];
            $deviceType = $validated['device_type'] ?? null;
            $seasonId = $validated['season_id'] ?? null;

            $content = $this->findPpvRentalContent($type, $contentId);

            if (!$content) {
                return response()->json([
                    'status' => 'error',
                    'message' => ucfirst($type) . ' not found'
                ], 404);
            }

            $baseQuery = $this->activePpvRentalQuery($userId, $deviceType);
            $isRented = false;
            $rental = null;
            $rentedBy = null;

            if ($type === 'episode') {
                $seasonId = $seasonId ?: $content->season_id;

                if ($seasonId) {
                    $rental = (clone $baseQuery)
                        ->where('movie_id', $seasonId)
                        ->orderByDesc('expiry_date')
                        ->first();

                    if ($rental) {
                        $isRented = true;
                        $rentedBy = 'season';
                    }
                }
            }

            if (!$isRented) {
                $rental = (clone $baseQuery)
                    ->where('movie_id', $contentId)
                    ->orderByDesc('expiry_date')
                    ->first();

                if ($rental) {
                    $isRented = true;
                    $rentedBy = $type;
                }
            }

            return response()->json([
                'status' => 'success',
                'data' => [
                    'type' => $type,
                    'movie_id' => $contentId,
                    'season_id' => $seasonId,
                    'user_id' => $userId,
                    'device_type' => $deviceType,
                    'isPayPerView' => (bool) $content->isPayPerView,
                    'isRented' => $isRented,
                    'rented_by' => $rentedBy,
                    'rentalPurchased' => $rental?->created_at?->format('F j, Y'),
                    'rentalExpiry' => $rental?->expiry_date?->format('F j, Y'),
                    'rental' => $rental ? [
                        'id' => $rental->id,
                        'payment_movie_id' => $rental->movie_id,
                        'transaction_id' => $rental->transaction_id,
                        'amount' => $rental->amount,
                        'currency' => $rental->currency,
                        'status' => $rental->status,
                        'expiry_date' => $rental->expiry_date,
                    ] : null,
                ]
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (Exception $e) {
            Log::error('Movie checkPayPerViewRental error', [
                'query' => $request->query(),
                'error' => $e->getMessage()
            ]);

            return $this->errorResponse('Failed to check pay per view rental', $e);
        }
    }

    private function findPpvRentalContent(string $type, string $contentId)
    {
        if ($type === 'movie') {
            return MovieModel::where('id', $contentId)->first();
        }

        return Episode::where('id', $contentId)->first();
    }

    private function activePpvRentalQuery(string $userId, ?string $deviceType = null)
    {
        $query = PaymentHistory::where('user_id', $userId)
            ->where('status', 'success')
            ->where('expiry_date', '>', now())
            ->where('app_payment_type', 'ppv');

        if ($deviceType) {
            $query->where('device_type', $deviceType);
        }

        return $query;
    }

    private function getPayPerViewMovieContent(string $movieId, float $discountPercent)
    {
        $movie = MovieModel::where('id', $movieId)->first();

        if (!$movie) {
            return response()->json([
                'status' => 'error',
                'message' => 'Movie not found'
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'type' => 'movie',
                'payment_movie_id' => $movie->id,
                'payment_options' => [
                    'movie' => $this->makePpvPaymentOption($movie->id, $movie->ppv_amount ?? 0, $discountPercent, $movie),
                ],
                'movie_id' => $movie->id,
                'movie_num' => $movie->num,
                'title' => $movie->title,
                'poster' => $movie->poster,
                'isPayPerView' => (bool) $movie->isPayPerView,
                'ppv_amount' => $movie->ppv_amount ?? 0,
                'discount_percent' => $discountPercent,
                'discount_amount' => $this->calculatePpvDiscountAmount($movie->ppv_amount ?? 0, $discountPercent),
                'final_ppv_price' => $this->totalPpvPrice($movie, $movie->ppv_amount ?? 0, $discountPercent),
                'price_breakdown' => app(PpvPricingService::class)->priceBreakdown(
                    $movie,
                    $this->calculateFinalPpvPrice($movie->ppv_amount ?? 0, $discountPercent),
                    (float) ($movie->ppv_amount ?? 0)
                ),
            ]
        ]);
    }

    private function getPayPerViewEpisodeContent(string $episodeId, float $discountPercent)
    {
        $episode = Episode::with([
            'season.movie',
            'season.episodes' => fn($query) => $query->orderBy('episode_number')
        ])->where('id', $episodeId)->first();

        if (!$episode) {
            return response()->json([
                'status' => 'error',
                'message' => 'Episode not found'
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'type' => 'episode',
                'payment_movie_id' => $episode->id,
                'payment_options' => [
                    'episode' => $this->makePpvPaymentOption($episode->id, $episode->amount ?? 0, $discountPercent, $episode),
                    'season' => ($episode->season && (bool) $episode->season->isPayPerView)
                        ? $this->makeSeasonPpvPaymentOption($episode->season, $discountPercent)
                        : null,
                ],
                'movie_id' => $episode->season?->movie_id,
                'episode_id' => $episode->id,
                'title' => $episode->title,
                'poster' => $episode->season?->movie?->poster
                    ?? $episode->season?->poster
                    ?? $episode->thumbnail,
                'isPayPerView' => (bool) $episode->isPayPerView,
                'ppv_amount' => $episode->amount ?? 0,
                'discount_percent' => $discountPercent,
                'discount_amount' => $this->calculatePpvDiscountAmount($episode->amount ?? 0, $discountPercent),
                'final_ppv_price' => $this->totalPpvPrice($episode, $episode->amount ?? 0, $discountPercent),
                'price_breakdown' => app(PpvPricingService::class)->priceBreakdown(
                    $episode,
                    $this->calculateFinalPpvPrice($episode->amount ?? 0, $discountPercent),
                    (float) ($episode->amount ?? 0)
                ),
                'season' => $episode->season ? [
                    'id' => $episode->season->id,
                    'movie_id' => $episode->season->movie_id,
                    'title' => $episode->season->title,
                    'poster' => $episode->season->poster,
                    'isPayPerView' => (bool) $episode->season->isPayPerView,
                    'ppv_amount' => $episode->season->amount ?? 0,
                    'ppv_gst_enabled' => (bool) $episode->season->ppv_gst_enabled,
                    'ppv_gst_amount' => (float) $episode->season->ppv_gst_amount,
                    'ppv_platform_fee_enabled' => (bool) $episode->season->ppv_platform_fee_enabled,
                    'ppv_platform_fee_amount' => (float) $episode->season->ppv_platform_fee_amount,
                    'ppv_share_enabled' => (bool) $episode->season->ppv_share_enabled,
                    'ppv_zostream_share_percent' => $episode->season->ppv_zostream_share_percent,
                    'ppv_owner_share_percent' => $episode->season->ppv_owner_share_percent,
                ] : null,
            ]
        ]);
    }

    private function makeSeasonPpvPaymentOption($season, float $discountPercent): array
    {
        $ppvEpisodes = $season->episodes
            ->filter(fn($episode) => (bool) $episode->isPayPerView);

        $episodeTotalAmount = (float) $ppvEpisodes->sum(fn($episode) => (float) ($episode->amount ?? 0));
        $seasonAmount = (float) ($season->amount ?? 0);

        $option = $this->makePpvPaymentOption($season->id, $seasonAmount, $discountPercent, $season);
        $episodesFinalPrice = (float) $ppvEpisodes->sum(fn ($episode) => $this->totalPpvPrice($episode, $episode->amount ?? 0, $discountPercent));

        return array_merge($option, [
            'ppv_episode_count' => $ppvEpisodes->count(),
            'ppv_episodes_total_amount' => round($episodeTotalAmount, 2),
            'ppv_episodes_discount_amount' => $this->calculatePpvDiscountAmount($episodeTotalAmount, $discountPercent),
            'ppv_episodes_final_price' => $episodesFinalPrice,
            'season_benefit_amount' => round(max($episodesFinalPrice - $option['final_ppv_price'], 0), 2),
            'season_benefit_message' => $this->makeSeasonBenefitMessage($episodesFinalPrice, $option['final_ppv_price']),
        ]);
    }

    private function getPpvDiscountPercent(
        ?string $subscriptionId,
        ?string $userId = null,
        bool $requireOwnerMatch = false
    ): float
    {
        return app(PpvPricingService::class)->discountForSubscription(
            $subscriptionId,
            $userId,
            $requireOwnerMatch
        );
    }

    private function makePpvPaymentOption(string $paymentMovieId, $amount, float $discountPercent, ?\Illuminate\Database\Eloquent\Model $item = null): array
    {
        $amount = (float) $amount;
        $discountedAmount = $this->calculateFinalPpvPrice($amount, $discountPercent);
        $breakdown = $item
            ? app(PpvPricingService::class)->priceBreakdown($item, $discountedAmount, $amount)
            : ['total_collect_amount' => $discountedAmount];

        return [
            'payment_movie_id' => $paymentMovieId,
            'ppv_amount' => round($amount, 2),
            'discount_percent' => round($discountPercent, 2),
            'discount_amount' => $this->calculatePpvDiscountAmount($amount, $discountPercent),
            'final_ppv_price' => (float) $breakdown['total_collect_amount'],
            'price_breakdown' => $breakdown,
        ];
    }

    private function totalPpvPrice($item, $amount, float $discountPercent): float
    {
        $discountedAmount = $this->calculateFinalPpvPrice($amount, $discountPercent);
        return (float) app(PpvPricingService::class)->priceBreakdown($item, $discountedAmount)['total_collect_amount'];
    }

    private function calculatePpvDiscountAmount($amount, float $discountPercent): float
    {
        return round(((float) $amount * $discountPercent) / 100, 2);
    }

    private function calculateFinalPpvPrice($amount, float $discountPercent): float
    {
        return round(max((float) $amount - $this->calculatePpvDiscountAmount($amount, $discountPercent), 0), 2);
    }

    private function makeSeasonBenefitMessage(float $episodesFinalPrice, float $seasonFinalPrice): string
    {
        $benefitAmount = round(max($episodesFinalPrice - $seasonFinalPrice, 0), 2);

        if ($benefitAmount <= 0) {
            return 'Rent the full season to unlock all PPV episodes in this season.';
        }

        return "Save {$benefitAmount} by renting the full season instead of renting PPV episodes one by one.";
    }

    /**
     * 🔓 Admin-only link fetch with instant backend decryption.
     */
    public function adminGetLink(Request $request, $id)
    {
        try {
            $type = strtolower($request->query('type', 'movie'));

            if (!in_array($type, ['movie', 'episode'], true)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Invalid type. Allowed: movie, episode'
                ], 422);
            }

            if ($type === 'episode') {
                $episode = Episode::with('season')
                    ->where('id', $id)
                    ->first();

                if (!$episode) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Episode not found'
                    ], 404);
                }

                $urls = VideoUrl::where('episode_id', $id)->get();

                if ($urls->isEmpty()) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'No video URLs found for this episode'
                    ], 404);
                }

                $links = $urls
                    ->filter(fn($item) => !empty($item->url))
                    ->map(function ($item) {
                        return [
                            'id' => $item->id,
                            'quality' => $item->quality,
                            'type' => $item->type,
                            'url' => $this->decryptAdminLink($item->url),
                        ];
                    })
                    ->values();

                return response()->json([
                    'status' => 'success',
                    'type' => 'episode',
                    'movie_id' => $episode->season?->movie_id,
                    'episode_id' => $episode->id,
                    'title' => $episode->title,
                    'links' => $links
                ]);
            }

            $movie = MovieModel::with('trailerRecords')->select([
                'num',
                'title',
                'url',
                'dash_url',
                'hls_url',
                'subtitle',
            ])
                ->where('id', $id)
                ->first();

            if (!$movie) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Movie not found'
                ], 404);
            }

            $links = collect([
                'url' => $movie->url,
                'dash_url' => $movie->dash_url,
                'hls_url' => $movie->hls_url,
                'trailer' => $movie->trailerRecords->first()?->url,
                'subtitle' => $movie->subtitle,
            ])
                ->filter(fn($value) => $value !== null && $value !== '')
                ->map(fn($value) => $this->decryptAdminLink($value))
                ->all();

            $trailers = $movie->trailerRecords->pluck('url')
                ->filter(fn($value) => $value !== null && $value !== '')
                ->map(fn($value) => $this->decryptAdminLink($value))
                ->values()
                ->all();

            if ($trailers !== []) {
                $links['trailers'] = $trailers;
            }

            if (empty($links)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'No video links found for this movie'
                ], 404);
            }

            return response()->json([
                'status' => 'success',
                'type' => 'movie',
                'movie_id' => $movie->num,
                'title' => $movie->title,
                'links' => $links
            ]);
        } catch (\Exception $e) {
            \Log::error('Movie adminGetLink error', [
                'id' => $id,
                'type' => $request->query('type', 'movie'),
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to fetch admin movie links',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    private function decryptAdminLink(?string $raw): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return $raw;
        }

        $rawParam = rawurldecode(trim($raw));
        $rawParam = str_replace(' ', '+', $rawParam);
        $b64 = strtr($rawParam, '-_', '+/');
        $pad = strlen($b64) % 4;

        if ($pad) {
            $b64 .= str_repeat('=', 4 - $pad);
        }

        $data = @base64_decode($b64, true);

        if ($data === false || strlen($data) < 17) {
            return $raw;
        }

        $iv = substr($data, 0, 16);
        $cipherText = substr($data, 16);

        if (strlen($iv) !== 16 || $cipherText === '') {
            return $raw;
        }

        $shaKey = 'd4c6198dabafb243b0d043a3c33a9fe171f81605158c267c7dfe5f66df29559a';
        $decryptionKey = hash('sha256', $shaKey, true);
        $decryptedMessage = openssl_decrypt(
            $cipherText,
            'aes-256-cbc',
            $decryptionKey,
            OPENSSL_RAW_DATA,
            $iv
        );

        if ($decryptedMessage === false) {
            return $raw;
        }

        $decryptedMessage = trim(str_replace(["\r", "\n"], '', $decryptedMessage));

        return filter_var($decryptedMessage, FILTER_VALIDATE_URL)
            ? $decryptedMessage
            : rawurldecode($decryptedMessage);
    }

    public function getMovies(Request $request)
    {

        $request->validate([
            'id' => 'nullable|string',
            'range' => 'nullable|string',
            'category' => 'nullable|string',
            'category_type' => 'nullable|string',
            'age_restriction' => 'nullable|string|in:true,false',
            'platform' => 'nullable|string',
        ]);

        // ✅ Header/Query mode detection
        $modeHeader = strtolower($request->header('X-Mode', ''));
        $isKidsByHeader = $modeHeader === 'kids';
        $isKidsByQuery = ($request->query('isChildMode') ?? 'false') === 'true';
        $isKidsMode = $isKidsByHeader || $isKidsByQuery;

        // ✅ Platform removed (always default)
        $platform = '';

        // ✅ Read user ID
        $userId = $request->header('X-User-Id') ?? $request->query('user_id', '');

        // ✅ Treat empty user ID same as Mizo-only user
        //$onlyMizoUser = $userId === 'AW7ovVnTdgWuvE1Uke7QTQ5OEQt1';
        $onlyMizoUser = empty($userId) || $userId === 'AW7ovVnTdgWuvE1Uke7QTQ5OEQt1';

        // ✅ Categories to hide per platform
        $hiddenByPlatform = [
            'ios' => ['Hollywood', 'Bollywood', '18+', 'Asian', 'Series', 'Documentary', 'Animation'],
            'tvos' => ['18+'],
            'macos' => [],
            'android' => [],
            'web' => [],
            '_default' => ['18+'],
        ];

        // ✅ Determine hidden categories
        $hiddenCategories = [];
        if (!$onlyMizoUser) {
            if ($isKidsMode) {
                $hiddenCategories = $hiddenByPlatform['_default'];
            }
        }

        $id = $request->query('id') ?? null;
        $range = $request->query('range') ?? null;
        $categoryKey = strtolower($request->query('category') ?? '');
        $categoryType = strtolower($request->query('category_type') ?? '');

        $ageRestriction = ($request->query('age_restriction') ?? 'false') === 'true' ? 1 : 0;
        if ($isKidsMode) {
            $ageRestriction = 0;
        }

        $isEnableRequest = filter_var($request->query('is_enable', true), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $isEnableRequest = $isEnableRequest === null ? true : $isEnableRequest;
        $catalogCache = app(PublicMovieCatalogCache::class);
        $cacheDimensions = $catalogCache->dimensions(
            'v2-home',
            $request,
            $isKidsMode,
            $onlyMizoUser,
            (bool) $ageRestriction,
            $isEnableRequest,
        );

        $applyKidsFilter = function (\Illuminate\Database\Eloquent\Builder $q) use ($isKidsMode) {
            if ($isKidsMode) {
                $q->where('isChildMode', 1);
            }
            return $q;
        };

        // ✅ Single Movie by ID
        if ($id) {
            $movie = $catalogCache->remember('v2-home-item', $cacheDimensions, function () use (
                $isEnableRequest,
                $applyKidsFilter,
                $onlyMizoUser,
                $id,
            ): array {
                $query = $isEnableRequest
                    ? MovieModel::with(['trailerRecords:id,movie_id,url'])->where('status', 'Published')->where('isEnable', 1)
                    : MovieModel::with(['trailerRecords:id,movie_id,url']);
                $query = $applyKidsFilter($query);
                if ($onlyMizoUser) {
                    $query->where('isMizo', 1);
                }
                $model = $query->where('id', $id)->first();

                return $model ? $this->transformMovie($model)->toArray() : [];
            });
            if ($movie === []) {
                return response()->json(['status' => 'error', 'message' => 'Movie not found']);
            }

            return response()->json($movie)
                ->header('Content-Type', 'application/json');
        }

        // ✅ Category/Range Fetch
        elseif ($range || $categoryKey) {
            $displayToColumn = [
                "hollywood" => "isHollywood",
                "bollywood" => "isBollywood",
                "mizo" => "isMizo",
                "animation" => "genre",
                "asian" => "isKorean",
                "most watched" => "mostwatch",
                "pay per view" => "isPayPerView",
                "new release" => "newrelease",
                "latest update" => "all",
                "trailer" => "trailer",
                "series" => "isSeason",
                "documentary" => "isDocumentary",
                "18+" => "isAgeRestricted",
                "free" => "free",
            ];

            $rangeParts = explode('-', $range ?? '1-10');
            $start = max(((int) $rangeParts[0] - 1), 0);
            $count = max(((int) $rangeParts[1] - $start), 10);

            $column = $categoryType ? $categoryKey : ($displayToColumn[$categoryKey] ?? null);
            if (!$column) {
                return response()->json(['status' => 'error', 'message' => 'Invalid category']);
            }

            $query = MovieModel::query()
                ->where('isEnable', 1)
                ->where('status', 'Published');

            $query = $applyKidsFilter($query);
            if ($onlyMizoUser) {
                $query->where('isMizo', 1);
            }

            if ($column === 'newrelease') {
                $query->whereNotNull('release_on')
                    ->when(!$ageRestriction, fn($q) => $q->where('isAgeRestricted', $ageRestriction));
                $fallbackOrder = 'release_on DESC';
            } elseif ($column === 'mostwatch') {
                $query->when(!$ageRestriction, fn($q) => $q->where('isAgeRestricted', $ageRestriction));
                $fallbackOrder = 'views DESC';
            } elseif ($column === 'all') {
                $query->when(!$ageRestriction, fn($q) => $q->where('isAgeRestricted', $ageRestriction));
                $this->orderByMovieUpdate($query);
            } elseif ($column === 'trailer') {
                $query->whereHas('trailerRecord', fn ($trailerQuery) => $trailerQuery
                    ->whereRaw("TRIM(url) <> ''"))
                    ->when(!$ageRestriction, fn($q) => $q->where('isAgeRestricted', $ageRestriction));
                $fallbackOrder = 'num DESC';
            } elseif ($column === 'free') {
                $query->where('isPremium', 0)
                    ->when(!$ageRestriction, fn($q) => $q->where('isAgeRestricted', $ageRestriction));
                $fallbackOrder = 'num DESC';
            } elseif (
                in_array($column, [
                    "isBollywood",
                    "isCompleted",
                    "isDocumentary",
                    "isDubbed",
                    "isEnable",
                    "isHollywood",
                    "isKorean",
                    "isMizo",
                    "isPayPerView",
                    "isPremium",
                    "isAgeRestricted",
                    "isSeason",
                    "isSubtitle"
                ])
            ) {
                $query->where($column, 1)
                    ->when(!$ageRestriction, fn($q) => $q->where('isAgeRestricted', $ageRestriction));
                $fallbackOrder = 'num DESC';
            } else {
                $query->where('genre', 'LIKE', "%$categoryKey%")
                    ->when(!$ageRestriction, fn($q) => $q->where('isAgeRestricted', $ageRestriction));
                $fallbackOrder = 'num DESC';
            }

            if ($column !== 'all') {
                $this->orderByUpdatedAtWithFallback($query, $fallbackOrder);
            }

            $movies = $catalogCache->remember('v2-home-list', $cacheDimensions, function () use (
                $query,
                $start,
                $count,
            ): array {
                $results = $query->with(['trailerRecords:id,movie_id,url'])
                    ->offset($start)
                    ->limit($count)
                    ->get();
                return $results->map(fn ($movie) => $this->transformMovie($movie)->toArray())->values()->all();
            });

            return response()->json(data: $movies)->header('Content-Type', 'application/json');
        }

        // ✅ Full sections response
        else {
            $categories = [
                "Latest Update" => ["where" => "1", "order" => "create_date DESC"],
                "Trailer" => ["where" => null, "order" => "num DESC"],
                "New Release" => ["where" => "release_on IS NOT NULL", "order" => "release_on DESC"],
                // "Most Watched" => ["where" => "1", "order" => "views DESC"],
                "Pay Per View" => ["where" => "isPayPerView = 1", "order" => "num DESC"],
                "Asian" => ["where" => "isKorean = 1", "order" => "num DESC"],
                "Series" => ["where" => "isSeason = 1", "order" => "num DESC"],
                "Hollywood" => ["where" => "isHollywood = 1", "order" => "num DESC"],
                "Animation" => ["where" => "genre LIKE '%Animation%'", "order" => "num DESC"],
                "18+" => ["where" => "isAgeRestricted = 1", "order" => "num DESC"],
                "Bollywood" => ["where" => "isBollywood = 1", "order" => "num DESC"],
                "Mizo" => ["where" => "isMizo = 1", "order" => "num DESC"],
                "Documentary" => ["where" => "isDocumentary = 1", "order" => "num DESC"],
                "Free" => ["where" => "isPremium = 0", "order" => "num DESC"],
            ];

            if (!$onlyMizoUser && $isKidsMode) {
                foreach ($hiddenCategories as $hiddenName) {
                    unset($categories[$hiddenName]);
                }
            }

            if ($isKidsMode) {
                unset($categories["18+"]);
            }

            $fetchSize = $isKidsMode ? 50 : 10;
            $watchList = collect();

            if (!empty($userId)) {
                $watchListBuilder = MovieModel::query()
                    ->with(['trailerRecords:id,movie_id,url'])
                    ->join('wist_list', 'wist_list.movie_id', '=', 'movie.id')
                    ->where('wist_list.uid', $userId)
                    ->where('movie.isEnable', 1)
                    ->where('movie.status', 'Published')
                    ->select('movie.*')
                    ->orderByDesc('wist_list.created_at')
                    ->limit($fetchSize);

                if ($isKidsMode) {
                    $watchListBuilder->where('movie.isChildMode', 1);
                }
                if ($onlyMizoUser) {
                    $watchListBuilder->where('movie.isMizo', 1);
                }
                if (!$ageRestriction) {
                    $watchListBuilder->where('movie.isAgeRestricted', 0);
                }

                $watchList = $watchListBuilder->get();

                $watchList = $watchList->take(10);
            }

            $publicSections = $catalogCache->remember('v2-home-sections', $cacheDimensions, function () use (
                $categories,
                $ageRestriction,
                $fetchSize,
                $isKidsMode,
                $onlyMizoUser,
            ): array {
                $sections = [];
                foreach ($categories as $name => $clause) {
                    if ($name === "18+" && !$ageRestriction) {
                        continue;
                    }

                    $where = $clause['where'];
                    $order = $clause['order'];
                    $builder = MovieModel::query()
                        ->where('isEnable', 1)
                        ->where('status', 'Published');

                    if ($name === 'Trailer') {
                        $builder->whereHas('trailerRecord', fn ($trailerQuery) => $trailerQuery
                            ->whereRaw("TRIM(url) <> ''"));
                    } else {
                        $builder->whereRaw($where);
                    }

                    if ($isKidsMode) {
                        $builder->where('isChildMode', 1);
                    }
                    if ($onlyMizoUser) {
                        $builder->where('isMizo', 1);
                    }

                    $builder->when(
                        !$ageRestriction && strpos((string) $where, 'isAgeRestricted') === false,
                        fn ($query) => $query->where('isAgeRestricted', 0)
                    );

                    if ($name === 'Latest Update') {
                        $this->orderByMovieUpdate($builder);
                    } else {
                        $this->orderByUpdatedAtWithFallback($builder, $order);
                    }

                    $list = $builder->with(['trailerRecords:id,movie_id,url'])
                        ->limit($fetchSize)
                        ->get();

                    $list = $list->take(10);

                    if (!$list->isEmpty()) {
                        $sections[$name] = $list
                            ->map(fn ($movie) => $this->transformMovie($movie)->toArray())
                            ->values()
                            ->all();
                    }
                }

                return $sections;
            });

            $data = [];
            foreach ($publicSections as $name => $movies) {
                $data[$name] = $movies;
                if ($name === 'Latest Update' && !$watchList->isEmpty()) {
                    $data['Watch List'] = $watchList
                        ->map(fn ($movie) => $this->transformMovie($movie)->toArray())
                        ->values()
                        ->all();
                }
            }

            return response()->json($data)->header('Content-Type', 'application/json');
        }
    }

    public function filter(Request $request)
    {
        try {
            $validated = $request->validate([
                'category' => 'nullable|string|max:100',
                'genre' => 'nullable|string|max:100',
                'range' => ['nullable', 'regex:/^\d+\-\d+$/'],
                'per_page' => 'nullable|integer|min:1|max:100',
                'page' => 'nullable|integer|min:1',
                'age_restriction' => 'nullable|string|in:true,false',
                'isChildMode' => 'nullable|string|in:true,false',
                'is_enable' => 'nullable|boolean',
                'status' => 'nullable|string|max:50',
                'sort_by' => 'nullable|string|in:num,title,views,create_date,release_on',
                'sort_dir' => 'nullable|string|in:asc,desc',
            ]);

            $userId = $request->header('X-User-Id') ?? $request->query('user_id', '');
            $onlyMizoUser = empty($userId) || $userId === 'AW7ovVnTdgWuvE1Uke7QTQ5OEQt1';

            $category = strtolower(trim((string) ($validated['category'] ?? '')));
            $genre = trim((string) ($validated['genre'] ?? ''));
            $includeAgeRestricted = ($request->query('age_restriction') ?? 'false') === 'true';
            $isKidsMode = strtolower($request->header('X-Mode', '')) === 'kids'
                || ($request->query('isChildMode') ?? 'false') === 'true';

            $categoryMap = [
                "hollywood" => "isHollywood",
                "bollywood" => "isBollywood",
                "mizo" => "isMizo",
                "animation" => "genre",
                "asian" => "isKorean",
                "most watched" => "mostwatch",
                "pay per view" => "isPayPerView",
                "new release" => "newrelease",
                "latest update" => "all",
                "series" => "isSeason",
                "documentary" => "isDocumentary",
                "18+" => "isAgeRestricted",
                "free" => "free",
            ];

            $query = MovieModel::query()
                ->with(['trailerRecords:id,movie_id,url'])
                ->where('isEnable', $request->filled('is_enable') ? (int) $request->boolean('is_enable') : 1)
                ->where('status', $validated['status'] ?? 'Published');

            if ($onlyMizoUser) {
                $query->where('isMizo', 1);
            }

            if ($isKidsMode) {
                $query->where('isChildMode', 1)
                    ->where('isAgeRestricted', 0);
            } elseif (!$includeAgeRestricted && $category !== '18+') {
                $query->where('isAgeRestricted', 0);
            }

            if ($category !== '') {
                $column = $categoryMap[$category] ?? null;

                if (!$column) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Invalid category',
                        'allowed_categories' => array_keys($categoryMap),
                    ], 422);
                }

                $this->applyFilterCategory($query, $column, $category);
            }

            if ($genre !== '') {
                $query->where('genre', 'LIKE', "%{$genre}%");
            }

            [$defaultSortBy, $defaultSortDir] = $this->defaultFilterSort($category);
            $sortBy = $validated['sort_by'] ?? $defaultSortBy;
            $sortDir = $validated['sort_dir'] ?? $defaultSortDir;

            $query->orderBy($sortBy, $sortDir);

            $payload = app(PublicMovieCatalogCache::class)->remember('movie-filter', [
                'filters' => $validated,
                'mizo_only' => $onlyMizoUser,
                'kids_mode' => $isKidsMode,
                'include_age_restricted' => $includeAgeRestricted,
                // Pagination links are absolute and differ between API versions
                // and hosts. Never share those links across request paths.
                'pagination_path' => \Illuminate\Pagination\Paginator::resolveCurrentPath(),
                'pagination_page' => \Illuminate\Pagination\Paginator::resolveCurrentPage(),
            ], function () use ($query, $validated, $category, $genre): array {
                $payload = [
                    'status' => 'success',
                    'filters' => ['category' => $category ?: null, 'genre' => $genre ?: null],
                ];

                if (!empty($validated['range'])) {
                    [$offset, $limit] = $this->parseMovieRange($validated['range']);
                    $movies = $query->offset($offset)->limit($limit)->get();
                    $payload['data'] = $movies->map(fn($movie) => $this->transformMovie($movie))->values()->toArray();

                    return $payload;
                }

                $movies = $query->paginate((int) ($validated['per_page'] ?? 15));
                $payload['data'] = $movies->getCollection()->map(fn($movie) => $this->transformMovie($movie))->values()->toArray();
                $payload['pagination'] = [
                    'current_page' => $movies->currentPage(),
                    'per_page' => $movies->perPage(),
                    'total' => $movies->total(),
                    'last_page' => $movies->lastPage(),
                    'next_page_url' => $movies->nextPageUrl(),
                ];

                return $payload;
            });

            return response()->json($payload);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], 422);
        } catch (Exception $e) {
            Log::error('Movie filter error', [
                'query' => $request->query(),
                'error' => $e->getMessage(),
            ]);

            return $this->errorResponse('Failed to filter movies', $e);
        }
    }

    public function genre(Request $request)
    {
        try {
            $validated = $request->validate([
                'genre' => 'nullable|string|max:255',
                'genres' => 'nullable',
                'match' => 'nullable|string|in:any,all',
                'range' => ['nullable', 'regex:/^\d+\-\d+$/'],
                'per_page' => 'nullable|integer|min:1|max:100',
                'page' => 'nullable|integer|min:1',
                'age_restriction' => 'nullable|string|in:true,false',
                'isChildMode' => 'nullable|string|in:true,false',
                'is_enable' => 'nullable|boolean',
                'status' => 'nullable|string|max:50',
                'sort_by' => 'nullable|string|in:num,title,views,create_date,release_on',
                'sort_dir' => 'nullable|string|in:asc,desc',
            ]);

            $requestedGenres = $this->normalizeRequestedGenres($request);

            if (empty($requestedGenres)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'At least one genre is required.',
                ], 422);
            }

            $userId = $request->header('X-User-Id') ?? $request->query('user_id', '');
            $onlyMizoUser = empty($userId) || $userId === 'AW7ovVnTdgWuvE1Uke7QTQ5OEQt1';
            $includeAgeRestricted = ($request->query('age_restriction') ?? 'false') === 'true';
            $isKidsMode = strtolower($request->header('X-Mode', '')) === 'kids'
                || ($request->query('isChildMode') ?? 'false') === 'true';
            $matchMode = strtolower($validated['match'] ?? 'any');
            $sortBy = $validated['sort_by'] ?? 'num';
            $sortDir = $validated['sort_dir'] ?? 'desc';

            $query = MovieModel::query()
                ->where('isEnable', $request->filled('is_enable') ? (int) $request->boolean('is_enable') : 1)
                ->where('status', $validated['status'] ?? 'Published')
                ->whereNotNull('genre')
                ->where(function ($query) use ($requestedGenres) {
                    foreach ($requestedGenres as $genre) {
                        $query->orWhere('genre', 'LIKE', "%{$genre}%");
                    }
                });

            if ($onlyMizoUser) {
                $query->where('isMizo', 1);
            }

            if ($isKidsMode) {
                $query->where('isChildMode', 1)
                    ->where('isAgeRestricted', 0);
            } elseif (!$includeAgeRestricted) {
                $query->where('isAgeRestricted', 0);
            }

            $query->orderBy($sortBy, $sortDir);

            // Genre tokenization supports legacy comma/pipe/slash and JSON
            // values, so keep its exact PHP semantics while selecting only
            // the compact fields needed to decide membership/order.
            $matchedNums = (clone $query)->toBase()->get(['num', 'genre'])
                ->filter(function ($movie) use ($matchMode, $requestedGenres) {
                    $movieGenres = $this->parseMovieGenreTokens($movie->genre);

                    if (empty($movieGenres)) {
                        return false;
                    }

                    $matches = array_intersect($requestedGenres, $movieGenres);

                    return $matchMode === 'all'
                        ? count($matches) === count($requestedGenres)
                        : count($matches) > 0;
                })
                ->pluck('num')
                ->values();

            if (!empty($validated['range'])) {
                [$offset, $limit] = $this->parseMovieRange($validated['range']);
                $movies = $this->loadCatalogMoviesByNumber($matchedNums->slice($offset, $limit)->all());

                return response()->json([
                    'status' => 'success',
                    'filters' => [
                        'genres' => $requestedGenres,
                        'match' => $matchMode,
                    ],
                    'data' => $movies->map(fn($movie) => $this->transformMovie($movie))->values(),
                    'total' => $matchedNums->count(),
                ]);
            }

            $perPage = (int) ($validated['per_page'] ?? 15);
            $currentPage = max((int) ($validated['page'] ?? 1), 1);
            $total = $matchedNums->count();
            $lastPage = max((int) ceil($total / $perPage), 1);
            $movies = $this->loadCatalogMoviesByNumber($matchedNums
                ->slice(($currentPage - 1) * $perPage, $perPage)
                ->all());

            return response()->json([
                'status' => 'success',
                'filters' => [
                    'genres' => $requestedGenres,
                    'match' => $matchMode,
                ],
                'data' => $movies->map(fn($movie) => $this->transformMovie($movie))->values(),
                'pagination' => [
                    'current_page' => $currentPage,
                    'per_page' => $perPage,
                    'total' => $total,
                    'last_page' => $lastPage,
                    'next_page_url' => $currentPage < $lastPage ? $request->fullUrlWithQuery(['page' => $currentPage + 1]) : null,
                ],
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], 422);
        } catch (Exception $e) {
            Log::error('Movie genre error', [
                'query' => $request->query(),
                'error' => $e->getMessage(),
            ]);

            return $this->errorResponse('Failed to fetch movies by genre', $e);
        }
    }

    private function applyFilterCategory($query, string $column, string $category): void
    {
        if ($column === 'genre') {
            $query->where('genre', 'LIKE', "%{$category}%");
            return;
        }

        if ($column === 'newrelease') {
            $query->whereNotNull('release_on');
            return;
        }

        if ($column === 'free') {
            $query->where('isPremium', 0);
            return;
        }

        if ($column === 'all' || $column === 'mostwatch') {
            return;
        }

        $query->where($column, 1);
    }

    private function orderByMovieUpdate($query): void
    {
        $query->orderByRaw('COALESCE(movie.updated_at, movie.create_date) DESC, movie.num DESC');
    }

    private function orderByUpdatedAtWithFallback($query, string $fallbackOrder): void
    {
        $query->orderByRaw('COALESCE(movie.updated_at, movie.create_date) DESC')
            ->orderByRaw($fallbackOrder);
    }

    private function defaultFilterSort(string $category): array
    {
        if ($category === 'most watched') {
            return ['views', 'desc'];
        }

        if ($category === 'new release') {
            return ['release_on', 'desc'];
        }

        if ($category === 'latest update') {
            return ['create_date', 'desc'];
        }

        return ['num', 'desc'];
    }

    private function parseMovieRange(string $range): array
    {
        [$from, $to] = array_map('intval', explode('-', $range));
        $from = max($from, 1);
        $to = max($to, $from);

        return [$from - 1, min(($to - $from) + 1, 100)];
    }

    /** Hydrate only the requested genre result page, preserving its SQL order. */
    private function loadCatalogMoviesByNumber(array $nums)
    {
        if ($nums === []) {
            return collect();
        }

        $moviesByNum = MovieModel::query()
            ->with(['trailerRecords:id,movie_id,url'])
            ->whereIn('num', $nums)
            ->get()
            ->keyBy('num');

        return collect($nums)->map(fn ($num) => $moviesByNum->get($num))->filter()->values();
    }

    private function normalizeRequestedGenres(Request $request): array
    {
        $rawGenres = [];

        if ($request->filled('genre')) {
            $rawGenres[] = $request->query('genre');
        }

        if ($request->filled('genres')) {
            $genres = $request->query('genres');
            $rawGenres = array_merge($rawGenres, is_array($genres) ? $genres : [$genres]);
        }

        return collect($rawGenres)
            ->flatMap(fn($value) => $this->parseMovieGenreTokens($value))
            ->unique()
            ->values()
            ->all();
    }

    private function parseMovieGenreTokens($value): array
    {
        if (is_array($value)) {
            return collect($value)
                ->flatMap(fn($item) => $this->parseMovieGenreTokens($item))
                ->unique()
                ->values()
                ->all();
        }

        $genreText = trim((string) $value);

        if ($genreText === '') {
            return [];
        }

        $decoded = json_decode($genreText, true);

        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $this->parseMovieGenreTokens($decoded);
        }

        return collect(preg_split('/[|,\/]+/', $genreText) ?: [])
            ->map(fn($genre) => strtolower(trim((string) $genre)))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function transformMovie($movie)
    {
        $movie->loadMissing('trailerRecords');
        $movie->setAttribute('trailers', $movie->trailerRecords->pluck('url')->values()->all());
        $movie->setAttribute('trailer', $movie->trailerRecords->first()?->url);
        $movie->unsetRelation('trailerRecords');

        foreach ([
            'isProtected',
            'isBollywood',
            'isCompleted',
            'isDocumentary',
            'isDubbed',
            'isEnable',
            'isHollywood',
            'isKorean',
            'isMizo',
            'isPayPerView',
            'isPremium',
            'isAgeRestricted',
            'isSeason',
            'isSubtitle'
        ] as $key) {
            $movie->$key = (bool) $movie->$key;
        }

        $movie->num = (int) $movie->num;
        $movie->views = (int) $movie->views;

        // remove streaming URLs
        unset(
            $movie->url,
            $movie->dash_url,
            $movie->hls_url,
            $movie->token
        );

        return $movie;
    }

    /**
     * 🧩 Common JSON error handler
     */
    private function errorResponse(string $message, Exception $e, int $code = 500)
    {
        return response()->json([
            'status' => 'error',
            'message' => $message,
            'error' => $e->getMessage(),
        ], $code);
    }

    public function getUrls($episodeId)
    {
        try {

            $urls = VideoUrl::where('episode_id', $episodeId)->get();

            return response()->json([
                'status' => 'success',
                'data' => $urls
            ]);

        } catch (\Exception $e) {

            \Log::error('Get video urls error: ' . $e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to fetch video urls'
            ], 500);
        }
    }

    public function latestUpdates(Request $request)
    {
        $perPage = $request->input('per_page', 10);

        $movies = MovieModel::query()
            ->leftJoin('seasons', 'seasons.movie_id', '=', 'movie.num')
            ->leftJoin('episodes', 'episodes.season_id', '=', 'seasons.id')
            ->select('movie.*')
            ->selectRaw('
            GREATEST(
                movie.created_at,
                COALESCE(MAX(seasons.created_at), movie.created_at),
                COALESCE(MAX(episodes.created_at), movie.created_at)
            ) as latest_created_at
        ')
            ->groupBy('movie.num')
            ->orderByDesc('latest_created_at')
            ->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'message' => 'Latest updates fetched successfully',
            'data' => $movies->items(),
            'pagination' => [
                'current_page' => $movies->currentPage(),
                'per_page' => $movies->perPage(),
                'total' => $movies->total(),
                'last_page' => $movies->lastPage(),
                'next_page_url' => $movies->nextPageUrl(),
            ],
        ]);
    }
}
