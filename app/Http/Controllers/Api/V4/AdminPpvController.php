<?php

namespace App\Http\Controllers\Api\V4;

use App\Http\Controllers\Controller;
use App\Models\MovieModel;
use App\Models\UserModel;
use App\Models\New\Episode;
use App\Models\New\PaymentHistory;
use App\Models\New\Season;
use App\Models\PPVPaymentModel;
use App\Services\PpvPricingService;
use App\Services\PpvOwnerLedger;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminPpvController extends Controller
{
    public function index(): JsonResponse
    {
        $successful = $this->newPpvPayments();
        $legacySuccessful = $this->legacyPpvPayments();

        $availableMovies = MovieModel::query()->where('isPayPerView', true)
            ->orderByDesc('num')->get(['num', 'title', 'poster', 'ppv_amount', 'ppv_gst_enabled', 'ppv_gst_amount', 'ppv_platform_fee_enabled', 'ppv_platform_fee_amount', 'ppv_share_enabled', 'ppv_zostream_share_percent', 'ppv_owner_share_percent']);
        $availableSeasons = Season::query()->where(function ($query): void {
            $query->where('isPayPerView', true)->orWhereHas('episodes', fn ($episodes) => $episodes->where('isPayPerView', true));
        })->orderByDesc('num')->get(['num', 'id', 'movie_id', 'season_number', 'title', 'poster', 'amount', 'isPayPerView', 'ppv_gst_enabled', 'ppv_gst_amount', 'ppv_platform_fee_enabled', 'ppv_platform_fee_amount', 'ppv_share_enabled', 'ppv_zostream_share_percent', 'ppv_owner_share_percent']);
        $availableEpisodes = Episode::query()->where('isPayPerView', true)
            ->with('season:id,movie_id,season_number,title')
            ->orderByDesc('num')->get(['num', 'id', 'season_id', 'episode_number', 'title', 'thumbnail', 'amount', 'ppv_gst_enabled', 'ppv_gst_amount', 'ppv_platform_fee_enabled', 'ppv_platform_fee_amount', 'ppv_share_enabled', 'ppv_zostream_share_percent', 'ppv_owner_share_percent']);
        $availableSeasons->each(function (Season $season) use ($availableEpisodes): void {
            $season->setAttribute('ppv_episode_count', $availableEpisodes->where('season_id', $season->id)->count());
        });

        $seasonsByMovie = $availableSeasons->groupBy('movie_id');
        $episodesByMovie = $availableEpisodes->groupBy(fn (Episode $episode) => $episode->season?->movie_id);
        $parentIds = $seasonsByMovie->keys()->merge($episodesByMovie->keys())->filter()->unique()->values();
        $parents = MovieModel::query()->whereIn('num', $parentIds)->get(['num', 'id', 'title', 'poster'])->keyBy('num');
        $series = $parentIds->map(function ($movieId) use ($parents, $seasonsByMovie, $episodesByMovie) {
            $parent = $parents->get($movieId);
            if (! $parent) {
                return null;
            }
            return [
                'movie_id' => (int) $movieId,
                'title' => $parent->title,
                'poster' => $parent->poster,
                'ppv_season_count' => $seasonsByMovie->get($movieId, collect())->where('isPayPerView', true)->count(),
                'ppv_episode_count' => $episodesByMovie->get($movieId, collect())->count(),
                'ppv_seasons' => $seasonsByMovie->get($movieId, collect())->values(),
                'ppv_episodes' => $episodesByMovie->get($movieId, collect())->values(),
            ];
        })->filter()->values();

        return response()->json([
            'status' => 'success',
            'data' => [
                'summary' => [
                    'available_movies' => $availableMovies->count(),
                    'available_seasons' => $availableSeasons->where('isPayPerView', true)->count(),
                    'available_episodes' => $availableEpisodes->count(),
                    'purchased_count' => (clone $successful)->count() + (clone $legacySuccessful)->count(),
                    'total_amount' => round((float) (clone $successful)->sum('amount') + (float) (clone $legacySuccessful)->sum('amount_paid'), 2),
                    'currency_totals' => $this->currencyTotals($successful, $legacySuccessful),
                ],
                'available' => [
                    'movies' => $availableMovies,
                    'series' => $series,
                ],
            ],
        ]);
    }

    public function purchases(Request $request): JsonResponse
    {
        $request->validate(['device_type' => 'nullable|string|in:mobile,browser,tv,desktop']);
        $contentIds = collect(explode(',', (string) $request->query('content_ids', $request->query('content_id', ''))))
            ->map(fn ($id) => trim($id))->filter()->unique()->values();
        $new = $this->newPpvPayments();
        $legacy = $this->legacyPpvPayments();
        if ($request->filled('type') && $request->filled('id')) {
            $ledger = app(PpvOwnerLedger::class);
            $canonical = $ledger->locked((string) $request->query('type'), (string) $request->query('id'), function ($scope) use ($ledger) {
                $ledger->sync($scope);
                return $ledger->earnings($scope)->where('eligible', true);
            });
            $new->whereIn('id', $canonical->where('source', 'current')->pluck('source_id'));
            $legacy->whereIn('id', $canonical->where('source', 'legacy')->pluck('source_id'));
        }
        if ($contentIds->isNotEmpty()) {
            $new->whereIn('movie_id', $contentIds);
            $legacy->whereIn('movie_id', $contentIds);
        }
        if ($request->filled('device_type')) {
            $new->where('device_type', $request->query('device_type'));
            $legacy->where('platform', $request->query('device_type'));
        }
        $userId = trim((string) $request->query('user_id', ''));
        if ($userId !== '') {
            // Legacy user/payment UID columns can have different MySQL collations.
            // Bind matching UIDs as values instead of comparing those columns in a subquery.
            $matchingUsers = UserModel::query()
                ->where('username', 'like', '%'.ltrim($userId, '@').'%')->pluck('uid');
            foreach ([$new, $legacy] as $payments) {
                $payments->where(function ($query) use ($userId, $matchingUsers) {
                    $query->where('user_id', 'like', '%'.$userId.'%')
                        ->orWhereIn('user_id', $matchingUsers);
                });
            }
        }
        $summary = [
            'purchase_count' => (clone $new)->count() + (clone $legacy)->count(),
            'total_amount' => round((float) (clone $new)->sum('amount') + (float) (clone $legacy)->sum('amount_paid'), 2),
            'currency_totals' => $this->currencyTotals($new, $legacy),
        ];
        $page = max((int) $request->query('page', 1), 1);
        $perPage = min(max((int) $request->query('per_page', 20), 1), 100);
        $offset = ($page - 1) * $perPage;
        $take = $offset + $perPage;
        $currentRows = (clone $new)->select(['id', 'user_id', 'movie_id', 'amount', 'currency', 'device_type', 'payment_gateway', 'transaction_id', 'payment_date', 'created_at', 'expiry_date', 'status', 'payment_method', 'payment_type'])
            ->selectRaw("'current' as source")->orderByDesc('created_at')->limit($take)->get();
        $legacyCurrency = DB::getSchemaBuilder()->hasColumn('ppv_payment', 'currency') ? 'currency' : DB::raw("'INR' as currency");
        $legacyRows = (clone $legacy)->select(['id', 'user_id', 'movie_id'])
            ->selectRaw('amount_paid as amount')
            ->addSelect($legacyCurrency)
            ->selectRaw('platform as device_type')
            ->selectRaw((DB::getSchemaBuilder()->hasColumn('ppv_payment', 'pg') ? 'pg' : 'NULL').' as payment_gateway')
            ->selectRaw('payment_id as transaction_id')
            ->selectRaw('purchase_date as payment_date')
            ->selectRaw('created_at')
            ->selectRaw('NULL as expiry_date')
            ->selectRaw('payment_status as status')
            ->selectRaw((DB::getSchemaBuilder()->hasColumn('ppv_payment', 'rental_period') ? 'rental_period' : 'NULL').' as rental_period')
            ->selectRaw("'legacy' as source")
            ->orderByDesc('created_at')->limit($take)->get();
        $rows = $currentRows->concat($legacyRows)->sortByDesc('created_at')->values()->slice($offset, $perPage)->values();
        $userColumns = array_intersect(['uid', 'name', 'username', 'mail', 'auth_phone', 'call'], DB::getSchemaBuilder()->getColumnListing('user'));
        $users = UserModel::query()->whereIn('uid', $rows->pluck('user_id')->filter()->unique())->get($userColumns)->keyBy('uid');
        $contentIds = $rows->pluck('movie_id')->filter()->map(fn ($id) => (string) $id)->unique()->values();
        $directContent = collect();
        $addContent = static function ($item, string $label) use ($directContent): void {
            $content = ['id' => $item->num, 'title' => trim($label.' '.($item->title ?: ''))];
            foreach ([$item->num, $item->id] as $key) {
                if ($key !== null && $key !== '') {
                    $directContent->put((string) $key, $content);
                }
            }
        };
        MovieModel::query()->where(fn ($query) => $query->whereIn('num', $contentIds)->orWhereIn('id', $contentIds))
            ->get(['num', 'id', 'title'])->each(fn ($movie) => $addContent($movie, ''));
        Season::query()->where(fn ($query) => $query->whereIn('num', $contentIds)->orWhereIn('id', $contentIds))
            ->get(['num', 'id', 'title'])->each(fn ($season) => $addContent($season, 'Season:'));
        $episodeIds = $contentIds->map(fn ($id) => str_contains($id, '_') ? str($id)->afterLast('_')->toString() : $id)->unique();
        $episodes = Episode::query()->where(fn ($query) => $query->whereIn('num', $episodeIds)->orWhereIn('id', $episodeIds))
            ->get(['num', 'id', 'title']);
        $episodes->each(fn ($episode) => $addContent($episode, 'Episode:'));
        $episodesById = $episodes->keyBy(fn ($episode) => (string) $episode->id);
        $checkedAt = now();
        $rows->each(function ($row) use ($users, $directContent, $episodesById, $checkedAt): void {
            $row->setAttribute('user', $users->get($row->user_id));
            $contentId = (string) $row->movie_id;
            $content = $directContent->get($contentId);
            if (! $content && str_contains($contentId, '_')) {
                $episode = $episodesById->get(str($contentId)->afterLast('_')->toString());
                $content = $episode ? ['id' => $episode->num, 'title' => 'Episode: '.$episode->title] : null;
            }
            $row->setAttribute('content', $content);
            $expiry = $row->expiry_date;
            $start = null;
            if ($row->source === 'legacy' && $row->payment_date && (int) $row->rental_period >= 7) {
                // Match the legacy DetailsController rental calculation (date-only expiry).
                $start = Carbon::parse($row->payment_date)->startOfDay();
                $expiry = $start->copy()->addDays((int) $row->rental_period);
            }
            $status = ! $expiry ? 'unknown'
                : ($expiry->lte($checkedAt) ? 'expired' : ($start && $start->gt($checkedAt) ? 'scheduled' : 'active'));
            $row->setAttribute('access', [
                'status' => $status,
                'expires_at' => $expiry?->toIso8601String(),
                'remaining_seconds' => $expiry ? max(0, (int) $checkedAt->diffInSeconds($expiry, false)) : null,
                'checked_at' => $checkedAt->toIso8601String(),
                'expiry_basis' => $row->source === 'legacy' ? 'purchase_date + rental_period (days)' : 'recorded expiry_date',
            ]);
        });
        $purchases = new LengthAwarePaginator($rows, $summary['purchase_count'], $perPage, $page, [
            'path' => $request->url(),
            'query' => $request->query(),
        ]);

        return response()->json(['status' => 'success', 'data' => $purchases, 'summary' => $summary]);
    }

    public function updatePurchase(Request $request, string $source, int $purchaseId): JsonResponse
    {
        $data = $request->validate([
            'device_type' => 'nullable|string|in:mobile,browser,tv,desktop',
            'expiry_date' => 'nullable|date',
            'rental_period' => 'nullable|integer|min:0|max:3650',
        ]);

        if ($source === 'current') {
            $purchase = $this->newPpvPayments()->find($purchaseId);
            if (! $purchase) {
                return response()->json(['status' => 'error', 'message' => 'PPV purchase not found.'], 404);
            }
            $purchase->device_type = $data['device_type'] ?? null;
            if (array_key_exists('expiry_date', $data)) {
                $purchase->expiry_date = $data['expiry_date'];
            }
        } else {
            $purchase = $this->legacyPpvPayments()->find($purchaseId);
            if (! $purchase) {
                return response()->json(['status' => 'error', 'message' => 'PPV purchase not found.'], 404);
            }
            $purchase->platform = $data['device_type'] ?? null;
            if (array_key_exists('rental_period', $data)) {
                $purchase->rental_period = $data['rental_period'];
            }
        }

        $purchase->save();

        return response()->json(['status' => 'success', 'message' => 'PPV purchase updated.']);
    }

    public function destroyPurchase(string $source, int $purchaseId): JsonResponse
    {
        $purchase = $source === 'current'
            ? $this->newPpvPayments()->find($purchaseId)
            : $this->legacyPpvPayments()->find($purchaseId);

        if (! $purchase) {
            return response()->json(['status' => 'error', 'message' => 'PPV purchase not found.'], 404);
        }

        $purchase->delete();

        return response()->json(['status' => 'success', 'message' => 'PPV purchase deleted.']);
    }

    public function show(string $type, string $id): JsonResponse
    {
        $item = match ($type) {
            'movie' => MovieModel::query()->where('num', $id)->orWhere('id', $id)->first(),
            'parent' => MovieModel::query()->with(['seasons' => fn ($query) => $query->where(function ($seasonQuery): void {
                $seasonQuery->where('isPayPerView', true)->orWhereHas('episodes', fn ($episodes) => $episodes->where('isPayPerView', true));
            }), 'seasons.episodes' => fn ($episodes) => $episodes->where('isPayPerView', true)->orderBy('episode_number')])->where('num', $id)->orWhere('id', $id)->first(),
            'season' => Season::query()->with(['movie:num,id,title,poster', 'episodes' => fn ($query) => $query->where('isPayPerView', true)->orderBy('episode_number')])->where('id', $id)->orWhere('num', $id)->first(),
            'episode' => Episode::query()->with('season.movie:num,id,title,poster')->where('id', $id)->orWhere('num', $id)->first(),
            default => null,
        };

        if (! $item) {
            return response()->json(['status' => 'error', 'message' => 'PPV content not found.'], 404);
        }

        $purchaseIds = match ($type) {
            'movie' => [$item->num, $item->id],
            'parent' => collect([$item->num, $item->id])->merge($item->seasons->flatMap(fn ($season) => [
                $season->num, $season->id, $season->movie_id,
                ...$season->episodes->flatMap(fn ($episode) => [$episode->num, $episode->id, $season->movie_id.'_'.$episode->id])->all(),
            ]))->all(),
            'season' => [$item->num, $item->id, $item->movie_id],
            'episode' => [$item->num, $item->id, $item->season_id, $item->season?->movie_id.'_'.$item->id],
            default => [],
        };
        if ($type === 'season') {
            $item->setAttribute('ppv_episode_count', $item->episodes->count());
        }

        if ($type === 'parent') {
            $item->seasons->each(function (Season $season): void {
                $season->setAttribute('ppv_episode_count', $season->episodes->count());
            });
            $item->setAttribute('ppv_season_count', $item->seasons->where('isPayPerView', true)->count());
            $item->setAttribute('ppv_episode_count', $item->seasons->sum(fn (Season $season) => $season->episodes->count()));
        }

        $baseAmount = match ($type) {
            'movie' => (float) ($item->ppv_amount ?? 0),
            'season', 'episode' => (float) ($item->amount ?? 0),
            default => 0.0,
        };
        $pricing = app(PpvPricingService::class);
        $priceBreakdown = in_array($type, ['movie', 'season', 'episode'], true)
            ? $pricing->priceBreakdown($item, $baseAmount)
            : null;
        if ($type === 'parent') {
            $item->seasons->each(function (Season $season) use ($pricing): void {
                $season->setAttribute('price_breakdown', $season->isPayPerView
                    ? $pricing->priceBreakdown($season, (float) ($season->amount ?? 0))
                    : null);
                $season->episodes->each(function (Episode $episode) use ($pricing): void {
                    $episode->setAttribute('price_breakdown', $pricing->priceBreakdown($episode, (float) ($episode->amount ?? 0)));
                });
            });
        } elseif ($type === 'season') {
            $item->episodes->each(function (Episode $episode) use ($pricing): void {
                $episode->setAttribute('price_breakdown', $pricing->priceBreakdown($episode, (float) ($episode->amount ?? 0)));
            });
        }

        return response()->json(['status' => 'success', 'data' => [
            'type' => $type,
            'item' => $item,
            'price_breakdown' => $priceBreakdown,
            'purchase_content_ids' => collect($purchaseIds)->filter()->unique()->values(),
        ]]);
    }

    private function newPpvPayments()
    {
        return PaymentHistory::query()->where('app_payment_type', 'ppv')->whereRaw('LOWER(status) = ?', ['success']);
    }

    private function legacyPpvPayments()
    {
        return PPVPaymentModel::query()->whereIn(DB::raw('LOWER(payment_status)'), ['success', 'captured', 'completed']);
    }

    private function currencyTotals($new, $legacy): array
    {
        $totals = (clone $new)->select('currency', DB::raw('SUM(amount) as total_amount'), DB::raw('COUNT(*) as purchase_count'))->groupBy('currency')->get()
            ->mapWithKeys(fn ($row) => [strtoupper($row->currency ?: 'INR') => ['currency' => strtoupper($row->currency ?: 'INR'), 'total_amount' => (float) $row->total_amount, 'purchase_count' => (int) $row->purchase_count]]);
        $legacyTotal = (float) (clone $legacy)->sum('amount_paid');
        $legacyCount = (int) (clone $legacy)->count();
        if ($legacyCount > 0) {
            $currency = DB::getSchemaBuilder()->hasColumn('ppv_payment', 'currency') ? 'currency' : null;
            if ($currency) {
                foreach ((clone $legacy)->select('currency', DB::raw('SUM(amount_paid) as total_amount'), DB::raw('COUNT(*) as purchase_count'))->groupBy('currency')->get() as $row) {
                    $key = strtoupper($row->currency ?: 'INR');
                    $current = $totals->get($key, ['currency' => $key, 'total_amount' => 0, 'purchase_count' => 0]);
                    $current['total_amount'] += (float) $row->total_amount;
                    $current['purchase_count'] += (int) $row->purchase_count;
                    $totals->put($key, $current);
                }
            } else {
                $current = $totals->get('INR', ['currency' => 'INR', 'total_amount' => 0, 'purchase_count' => 0]);
                $current['total_amount'] += $legacyTotal;
                $current['purchase_count'] += $legacyCount;
                $totals->put('INR', $current);
            }
        }
        return $totals->values()->all();
    }
}
