<?php

namespace Tests\Feature;

use App\Models\SessionTokenModel;
use App\Services\PpvOwnerLedger;
use App\Services\PpvPurchasePricing;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class PpvOwnerPaymentsTest extends TestCase
{
    private string $base = '/api/v4/admin/catalog/ppv/movie/movie-one';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'app.timezone' => 'UTC']);
        DB::purge('sqlite');
        $this->travelTo(now()->setDate(2026, 12, 4)->setTime(12, 0));
        Schema::create('session_tokens', function (Blueprint $t) {
            $t->id();
            $t->string('user_id');
            $t->string('access_token');
            $t->string('refresh_token')->nullable();
            $t->dateTime('access_expires_at');
            $t->dateTime('refresh_expires_at')->nullable();
            $t->string('device_id')->nullable();
            $t->timestamps();
        });
        Schema::create('admin_users', function (Blueprint $t) {
            $t->id();
            $t->string('admin_uid');
            $t->timestamps();
        });
        DB::table('session_tokens')->insert(['user_id' => 'admin-one', 'access_token' => SessionTokenModel::digest('owner-admin-token'), 'access_expires_at' => now()->addHour(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('admin_users')->insert(['admin_uid' => 'admin-one']);
        Schema::create('user', function (Blueprint $t) {
            $t->increments('num');
            $t->string('uid');
            $t->string('username')->nullable();
            $t->string('auth_phone')->nullable();
        });
        foreach (['movie', 'seasons', 'episodes'] as $table) {
            Schema::create($table, function (Blueprint $t) use ($table) {
                $t->increments('num');
                $t->string('id')->unique();
                $t->string('title');
                if ($table === 'seasons') {
                    $t->string('movie_id');
                }
                if ($table === 'episodes') {
                    $t->string('season_id');
                }
                $t->boolean('isPayPerView')->default(true);
                $t->boolean('isEnable')->default(true);
                $t->boolean('is_active')->default(true);
                $t->string('status')->default('Published');
                $t->decimal($table === 'movie' ? 'ppv_amount' : 'amount', 12, 2)->default(100);
                $t->boolean('ppv_share_enabled')->default(true);
                $t->decimal('ppv_owner_share_percent', 5, 2)->default(70);
                $t->decimal('ppv_zostream_share_percent', 5, 2)->default(30);
            });
        }
        foreach (['n_payment_histories', 'ppv_payment'] as $table) {
            Schema::create($table, function (Blueprint $t) use ($table) {
                $t->id();
                $t->string('movie_id');
                $t->string('user_id')->default('viewer');
                $t->string('currency')->nullable()->default('INR');
                $t->string('transaction_id')->nullable();
                $t->string('payment_id')->nullable();
                $t->string('payment_gateway')->nullable();
                $t->string('pg')->nullable();
                $t->json('meta')->nullable();
                if ($table === 'n_payment_histories') {
                    $t->unsignedInteger('subscription_id')->nullable();
                    $t->string('device_type')->nullable();
                    $t->string('payment_method')->nullable();
                    $t->string('payment_type')->nullable();
                    $t->dateTime('expiry_date')->nullable();
                    $t->string('app_payment_type')->default('ppv');
                    $t->string('status')->default('success');
                    $t->decimal('amount')->default(80);
                    $t->dateTime('payment_date')->nullable();
                } else {
                    $t->string('platform')->nullable();
                    $t->integer('rental_period')->nullable();
                    $t->string('payment_status')->default('captured');
                    $t->decimal('amount_paid')->default(100);
                    $t->dateTime('purchase_date')->nullable();
                }
                $t->timestamps();
            });
        }
        (require database_path('migrations/2026_12_04_000001_create_ppv_owner_ledger.php'))->up();
        (require database_path('migrations/2026_12_04_000002_create_ppv_owner_settlement_schedule.php'))->up();
        (require database_path('migrations/2026_12_04_000003_allow_ppv_owner_schedule_to_wait_for_first_purchase.php'))->up();
        (require database_path('migrations/2026_12_04_000004_harden_ppv_owner_accounting.php'))->up();
        DB::table('movie')->insert(['num' => 10, 'id' => 'movie-one', 'title' => 'PPV movie']);
        $this->withHeaders(['Authorization' => 'Bearer owner-admin-token', 'X-Client-Platform' => 'admin', 'X-Client-Version' => 'test']);
    }

    private function fixturePricingSnapshot(string $contentId = 'movie-one', string $currency = 'INR', int $collected = 8000): string
    {
        foreach (['movie', 'seasons', 'episodes'] as $table) {
            $q = DB::table($table)->where('id', $contentId);
            if ($table === 'movie') {
                $q->orWhere('num', $contentId);
            }
            $row = $q->first();
            if (! $row && $table === 'episodes' && str_contains($contentId, '_')) {
                $row = DB::table('episodes')->where('id', explode('_', $contentId, 2)[1])->first();
            }
            if (! $row) {
                continue;
            }
            $type = ['movie' => 'movie', 'seasons' => 'season', 'episodes' => 'episode'][$table];

            return json_encode(app(PpvPurchasePricing::class)->make($type, $row->num, $currency,
                PpvPurchasePricing::cents((string) ($table === 'movie' ? $row->ppv_amount : $row->amount)),
                PpvPurchasePricing::cents((string) $row->ppv_owner_share_percent), 0, 0, $collected, true, 'checkout'));
        }
        throw new \LogicException('Missing test content');
    }

    private function sale(string $date, array $extra = []): void
    {
        $data = [...['movie_id' => 'movie-one', 'amount' => min(80, (float) DB::table('movie')->value('ppv_amount')), 'payment_date' => $date, 'created_at' => $date], ...$extra];
        if (! array_key_exists('ppv_pricing_snapshot', $extra)) {
            $data['ppv_pricing_snapshot'] = $this->fixturePricingSnapshot($data['movie_id'], $data['currency'] ?? 'INR', PpvPurchasePricing::cents((string) $data['amount']));
        }
        DB::table('n_payment_histories')->insert($data);
    }

    private function payment(array $extra = []): array
    {
        return [...['start' => '2026-11-01', 'end' => '2026-11-30', 'request_id' => (string) Str::uuid(), 'owner_name' => 'Content Owner', 'paid_on' => '2026-12-04', 'currency' => 'INR', 'amount' => '50.00', 'method' => 'bank', 'reference' => 'TX123'], ...$extra];
    }

    private function report(string $start = '2026-11-01', string $end = '2026-11-30', ?string $base = null): array
    {
        return $this->getJson(($base ?? $this->base).'/owner-payments?'.http_build_query(['start' => $start, 'end' => $end, 'group' => 'weekly']))->assertOk()->json('data.data');
    }

    public function test_partial_payments_later_month_weekly_and_monthly_share_one_balance(): void
    {
        $this->sale('2026-11-03 12:00:00');
        $this->sale('2026-11-20 12:00:00');
        $this->sale('2026-12-02 12:00:00');
        $this->postJson($this->base.'/owner-payments', $this->payment())->assertCreated();
        $monthly = $this->report();
        $this->assertSame(14000, $monthly['totals'][0]['earned_cents']);
        $this->assertSame(5000, $monthly['totals'][0]['paid_cents']);
        $this->assertSame(9000, $monthly['totals'][0]['balance_cents']);
        $this->assertSame('Partially paid', $monthly['totals'][0]['status']);
        $this->assertSame(16000, $monthly['all_time'][0]['balance_cents']);
        $this->postJson($this->base.'/owner-payments', $this->payment(['start' => '2026-11-02', 'end' => '2026-11-08', 'amount' => '20.00']))->assertCreated();
        $this->assertSame('Paid', $this->report('2026-11-02', '2026-11-08')['totals'][0]['status']);
        $this->assertSame(7000, $this->report()['totals'][0]['balance_cents']);
        $this->assertSame(7000, $this->report('2026-12-01', '2026-12-31')['totals'][0]['balance_cents']);
        $this->assertSame(2, DB::table('ppv_owner_payments')->count());
        $this->assertSame('admin-one', DB::table('ppv_owner_payments')->value('created_by'));
    }

    public function test_public_owner_payouts_follow_sales_period_and_hide_private_payment_fields(): void
    {
        $this->sale('2026-11-03 12:00:00');
        $this->sale('2026-12-02 12:00:00');
        $this->postJson($this->base.'/owner-payments', $this->payment([
            'owner_name' => 'Private Owner', 'reference' => 'PRIVATE-BANK-REF', 'note' => 'Private payout note',
        ]))->assertCreated();

        $response = $this->withHeaders(['Authorization' => ''])->get('/ppv/movie/movie-one');
        $response->assertOk()->assertSee('Content owner share &amp; payouts', false)
            ->assertSee('Paid to owner')->assertSee('Outstanding balance')->assertSee('04 Dec 2026')
            ->assertViewHas('ownerPayouts', fn ($p) => $p['totals'][0] === [
                'currency' => 'INR', 'earned' => 140, 'paid' => 50, 'balance' => 90,
                'status' => 'Partially paid', 'issue_count' => 0,
            ] && $p['payments'] === [['paid_on' => '2026-12-04', 'currency' => 'INR', 'amount' => 50]])
            ->assertDontSee('Private Owner')->assertDontSee('PRIVATE-BANK-REF')
            ->assertDontSee('Private payout note')->assertDontSee('admin-one');

        $this->get('/ppv/movie/movie-one?period=month')->assertOk()
            ->assertViewHas('ownerPayouts', fn ($p) => $p['totals'][0]['earned'] === 70
                && $p['totals'][0]['paid'] === 0 && $p['totals'][0]['balance'] === 70 && $p['payments'] === []);
        $this->get('/ppv/movie/movie-one?period=today')->assertOk()
            ->assertSee('No owner earnings in this report period.')
            ->assertSee('No payouts recorded for these sales.');
    }

    public function test_public_episode_only_shows_its_allocated_part_of_a_parent_payout(): void
    {
        DB::table('seasons')->insert(['num' => 20, 'id' => 'season-one', 'movie_id' => '10', 'title' => 'Season one']);
        DB::table('episodes')->insert(['num' => 30, 'id' => 'episode-one', 'season_id' => 'season-one', 'title' => 'Episode one']);
        $this->sale('2026-11-03', ['movie_id' => 'season-one']);
        $this->sale('2026-11-04', ['movie_id' => 'episode-one']);
        $this->postJson('/api/v4/admin/catalog/ppv/parent/10/owner-payments', $this->payment(['amount' => '100.00']))->assertCreated();

        $this->withHeaders(['Authorization' => ''])->get('/ppv/parent/10')->assertOk()
            ->assertSee('Content owner share &amp; payouts', false)
            ->assertViewHas('ownerPayouts', fn ($p) => $p['totals'][0]['earned'] === 140
                && $p['totals'][0]['paid'] === 100 && $p['payments'][0]['amount'] === 100);
        $this->get('/ppv/episode/episode-one')->assertOk()
            ->assertViewHas('ownerPayouts', fn ($p) => $p['totals'][0]['paid'] === 30
                && $p['payments'][0]['amount'] === 30);
    }

    public function test_retries_are_idempotent_and_overpayment_precision_and_conflicting_retries_are_rejected(): void
    {
        $this->sale('2026-11-03');
        $body = $this->payment();
        $id = $this->postJson($this->base.'/owner-payments', $body)->assertCreated()->json('data.data.id');
        $this->postJson($this->base.'/owner-payments', $body)->assertOk()->assertJsonPath('data.data.id', $id);
        $this->postJson($this->base.'/owner-payments', [...$body, 'amount' => '10.00'])->assertStatus(409);
        $this->postJson($this->base.'/owner-payments', $this->payment(['amount' => '20.01']))->assertUnprocessable();
        $this->postJson($this->base.'/owner-payments', $this->payment(['amount' => '0.001']))->assertUnprocessable();
        $this->postJson($this->base.'/owner-payments', $this->payment(['amount' => '-1']))->assertUnprocessable();
        $this->postJson($this->base.'/owner-payments', $this->payment(['paid_on' => '2026-12-05']))->assertUnprocessable();
        $this->postJson($this->base.'/owner-payments', $this->payment(['currency' => 'USD']))->assertUnprocessable();
        $this->assertSame(1, DB::table('ppv_owner_payments')->count());
    }

    public function test_parent_and_episode_views_do_not_double_count_or_use_colliding_numeric_ids(): void
    {
        DB::table('seasons')->insert(['num' => 10, 'id' => 'season-one', 'movie_id' => '10', 'title' => 'Season']);
        DB::table('episodes')->insert(['num' => 10, 'id' => 'episode-one', 'season_id' => 'season-one', 'title' => 'Episode']);
        foreach (['movie-one', '10', 'season-one', 'episode-one', '10_episode-one'] as $id) {
            $this->sale('2026-11-03', ['movie_id' => $id]);
        }
        $episode = '/api/v4/admin/catalog/ppv/episode/episode-one';
        $parent = '/api/v4/admin/catalog/ppv/parent/10';
        $this->assertSame(14000, $this->report(base: $episode)['totals'][0]['earned_cents']);
        $this->postJson($parent.'/owner-payments', $this->payment(['amount' => '350.00']))->assertCreated();
        $this->assertSame(0, $this->report(base: $episode)['totals'][0]['balance_cents']);
        $this->assertSame(35000, $this->report(base: $parent)['totals'][0]['paid_cents']);
        $this->postJson($episode.'/owner-payments', $this->payment(['amount' => '1.00']))->assertUnprocessable();
        DB::table('episodes')->update(['isPayPerView' => false]);
        $this->assertSame(35000, $this->report(base: $parent)['totals'][0]['paid_cents']);
    }

    public function test_invoices_preserve_issued_balance_and_do_not_record_payments_and_download_as_pdf(): void
    {
        $this->sale('2026-11-03');
        $body = ['start' => '2026-11-01', 'end' => '2026-11-30', 'owner_name' => 'Owner & Studio', 'request_id' => (string) Str::uuid()];
        $response = $this->postJson($this->base.'/owner-invoices', $body)->assertCreated();
        $invoiceId = $response->json('data.data.id');
        $this->postJson($this->base.'/owner-invoices', $body)->assertOk()->assertJsonPath('data.data.id', $invoiceId);
        $this->assertSame(0, DB::table('ppv_owner_payments')->count());
        $this->postJson($this->base.'/owner-payments', $this->payment())->assertCreated();
        $snapshot = json_decode(DB::table('ppv_owner_invoices')->value('snapshot'), true);
        $this->assertSame(7000, $snapshot['totals'][0]['balance_cents']);
        $this->assertSame(1, $snapshot['sales_count']);
        $this->assertSame(['count' => 0, 'last_paid_on' => null], $snapshot['payment_summary']);
        $this->assertArrayNotHasKey('payments', $snapshot);
        $this->assertSame(2000, $this->report()['totals'][0]['balance_cents']);
        $ledger = app(PpvOwnerLedger::class);
        $scope = $ledger->scope('movie', 'movie-one');
        $summary = $ledger->statement($ledger->earnings($scope), '2026-11-01', '2026-11-30', false);
        $this->assertSame(['count' => 1, 'last_paid_on' => '2026-12-04'], $summary['payment_summary']);
        $this->assertArrayNotHasKey('payments', $summary);
        $pdf = $this->get('/api/v4/admin/catalog/ppv/owner-invoices/'.$invoiceId.'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertCount(1, $this->report()['invoices']);
    }

    public function test_invoice_stays_one_page_with_large_legacy_payment_history(): void
    {
        $total = ['currency' => 'INR', 'earned_cents' => 2000000, 'paid_cents' => 1200000,
            'balance_cents' => 800000, 'status' => 'Partially paid'];
        $snapshot = ['content_title' => 'Sample movie', 'owner_name' => 'Sample owner',
            'start' => '2026-11-01', 'end' => '2026-11-30', 'issued_at' => '2026-12-01T00:00:00+05:30',
            'sales_count' => 100, 'totals' => [$total],
            'payments' => array_fill(0, 1000, ['paid_on' => '2026-12-02', 'reference' => 'HISTORY-ROW'])];
        $html = view('ppv-owner-invoice', ['number' => 'SAMPLE-INVOICE', 'statement' => $snapshot, 'live' => null])->render();
        $this->assertStringContainsString('01 Nov 2026', $html);
        $this->assertStringContainsString('30 Nov 2026', $html);
        $this->assertStringContainsString('2026-11-30 23:59:59 IST', $html);
        $this->assertStringContainsString('<b>100</b> PPV purchases', $html);
        $this->assertStringContainsString('1,000 owner payment(s)', $html);
        $this->assertStringNotContainsString('HISTORY-ROW', $html);
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadHTML($html)->setPaper('a4');
        $pdf->output();
        $this->assertSame(1, $pdf->getDomPDF()->getCanvas()->get_page_count());
    }

    public function test_india_boundaries_legacy_fallback_currencies_and_refunds(): void
    {
        $this->sale('2026-10-31 18:30:00'); // November 1 in India.
        $this->sale('2026-10-31 18:29:59');
        $this->sale('2026-11-30 18:30:00'); // December 1 in India.
        $this->sale('2026-11-04', ['currency' => 'USD']);
        $this->sale('2026-11-04', ['status' => 'failed']);
        DB::table('ppv_payment')->insert(['movie_id' => '10', 'created_at' => '2026-11-04', 'currency' => 'INR', 'ppv_pricing_snapshot' => $this->fixturePricingSnapshot('10', 'INR', 10000)]);
        $totals = collect($this->report()['totals'])->keyBy('currency');
        $this->assertSame(14000, $totals['INR']['earned_cents']);
        $this->assertSame(7000, $totals['USD']['earned_cents']);
        $this->postJson($this->base.'/owner-payments', $this->payment(['amount' => '140.00']))->assertCreated();
        DB::table('n_payment_histories')->where('id', 1)->update(['status' => 'refunded']);
        $totals = collect($this->report()['totals'])->keyBy('currency');
        $this->assertSame(-7000, $totals['INR']['balance_cents']);
        $this->assertSame('Credit', $totals['INR']['status']);
    }

    public function test_earnings_snapshot_is_stable_and_customer_search_cannot_change_balance(): void
    {
        $this->sale('2026-11-03');
        $this->report();
        DB::table('movie')->update(['ppv_amount' => 200, 'ppv_owner_share_percent' => 50]);
        $this->assertSame(7000, $this->report()['totals'][0]['earned_cents']);
        $this->sale('2026-11-04');
        $this->assertSame(17000, $this->report()['totals'][0]['earned_cents']);
        $this->getJson($this->base.'/owner-payments?start=2026-11-01&end=2026-11-30&user_id=nonexistent')->assertOk()->assertJsonPath('data.data.totals.0.earned_cents', 17000);
    }

    public function test_records_with_no_date_are_visible_as_unallocated_and_money_rounds_in_minor_units(): void
    {
        DB::table('movie')->update(['ppv_amount' => '0.05', 'ppv_owner_share_percent' => '50.00']);
        DB::table('n_payment_histories')->insert(['movie_id' => 'movie-one', 'amount' => '0.05', 'ppv_pricing_snapshot' => $this->fixturePricingSnapshot('movie-one', 'INR', 5)]);
        $this->sale('2026-11-03');
        $report = $this->report();
        $this->assertSame(1, $report['undated_count']);
        $this->assertSame(3, $report['totals'][0]['earned_cents']);
        $this->assertSame(6, $report['all_time'][0]['earned_cents']);
        $this->assertSame(12345678901, app(PpvOwnerLedger::class)->cents('123456789.01'));
    }

    public function test_guest_and_non_admin_cannot_access_balances_payments_or_invoices(): void
    {
        $this->withHeaders(['Authorization' => ''])->getJson($this->base.'/owner-payments?start=2026-11-01&end=2026-11-30')->assertUnauthorized();
        $this->withHeaders(['Authorization' => 'Bearer owner-admin-token']);
        DB::table('admin_users')->delete();
        $this->getJson($this->base.'/owner-payments?start=2026-11-01&end=2026-11-30')->assertForbidden();
        $this->postJson($this->base.'/owner-payments', $this->payment())->assertForbidden();
        $this->postJson($this->base.'/owner-invoices', [])->assertForbidden();
        $this->putJson($this->base.'/owner-schedule', [])->assertForbidden();
        $this->postJson($this->base.'/owner-settlements/pay', [])->assertForbidden();
        $this->getJson('/api/v4/admin/catalog/ppv/owner-invoices/'.Str::uuid().'/pdf')->assertForbidden();
    }

    private function configureSchedule(string $cadence = 'monthly', ?string $base = null, ?string $start = null): void
    {
        $body = ['cadence' => $cadence, 'owner_name' => 'Content Owner'];
        if ($start) {
            $body['starts_on'] = $start;
        }
        $this->putJson(($base ?? $this->base).'/owner-schedule', $body)->assertOk();
    }

    private function markBody(array $period, int $amount, array $extra = []): array
    {
        return [...['mode' => 'period', 'period_id' => $period['id'], 'request_id' => (string) Str::uuid(),
            'currency' => 'INR', 'expected_balance_cents' => $amount], ...$extra];
    }

    public function test_monthly_schedule_automatically_creates_unpaid_periods_and_completed_invoices(): void
    {
        $this->sale('2026-11-03');
        $this->sale('2026-11-20');
        $this->sale('2026-12-02');
        $this->configureSchedule();
        $report = $this->report();
        $periods = collect($report['settlements'])->keyBy('starts_on');
        $this->assertSame('monthly', $report['schedule']['cadence']);
        $this->assertSame('2026-11-01', $report['schedule']['starts_on']);
        $this->assertCount(2, $periods);
        $this->assertSame('Unpaid', $periods['2026-11-01']['status']);
        $this->assertNotNull($periods['2026-11-01']['invoice_id']);
        $this->assertNull($periods['2026-12-01']['closed_at']);
        $this->assertNull($periods['2026-12-01']['invoice_id']);
        $this->assertSame(0, DB::table('ppv_owner_payments')->count());
        $this->postJson($this->base.'/owner-settlements/pay', $this->markBody($periods['2026-11-01'], 14000))->assertCreated();
        $after = $this->report();
        $periods = collect($after['settlements'])->keyBy('starts_on');
        $this->assertSame('Paid', $periods['2026-11-01']['status']);
        $this->assertSame('Unpaid', $periods['2026-12-01']['status']);
        $this->assertSame(7000, $after['all_time'][0]['balance_cents']);
        $this->assertSame(0, $after['closed_outstanding'][0]['balance_cents']);
        $this->assertSame('2026-12-04', DB::table('ppv_owner_payments')->value('paid_on'));
        $this->assertSame(1, DB::table('ppv_owner_invoices')->count());
    }

    public function test_marking_one_week_updates_total_and_pay_all_clears_other_unpaid_completed_weeks(): void
    {
        $this->sale('2026-11-03');
        $this->sale('2026-11-17');
        $this->sale('2026-12-02');
        $this->configureSchedule('weekly');
        $periods = collect($this->report()['settlements'])->keyBy('starts_on');
        $this->assertCount(5, $periods);
        $this->postJson($this->base.'/owner-settlements/pay', $this->markBody($periods['2026-11-02'], 7000))->assertCreated();
        $report = $this->report();
        $periods = collect($report['settlements'])->keyBy('starts_on');
        $this->assertSame('Paid', $periods['2026-11-02']['status']);
        $this->assertSame('Unpaid', $periods['2026-11-16']['status']);
        $this->assertSame(7000, $report['closed_outstanding'][0]['balance_cents']);
        $body = ['mode' => 'all', 'owner_name' => 'Content Owner', 'currency' => 'INR',
            'expected_balance_cents' => 7000, 'request_id' => (string) Str::uuid()];
        $this->postJson($this->base.'/owner-settlements/pay', $body)->assertCreated();
        $report = $this->report();
        $periods = collect($report['settlements'])->keyBy('starts_on');
        $this->assertSame('Paid', $periods['2026-11-16']['status']);
        $this->assertSame('Unpaid', $periods['2026-11-30']['status']);
        $this->assertSame(0, $report['closed_outstanding'][0]['balance_cents']);
        $this->assertSame(7000, $report['all_time'][0]['balance_cents']);
        $this->assertSame(2, DB::table('ppv_owner_payments')->count());
    }

    public function test_paid_click_is_idempotent_rejects_stale_amounts_and_does_not_pay_an_open_period(): void
    {
        $this->sale('2026-11-03');
        $this->sale('2026-12-02');
        $this->configureSchedule();
        $periods = collect($this->report()['settlements'])->keyBy('starts_on');
        $this->postJson($this->base.'/owner-settlements/pay', $this->markBody($periods['2026-12-01'], 7000))->assertUnprocessable();
        $body = $this->markBody($periods['2026-11-01'], 7000);
        $this->postJson($this->base.'/owner-payments', $this->payment(['amount' => '20.00']))->assertCreated();
        $this->postJson($this->base.'/owner-settlements/pay', $body)->assertStatus(409);
        $body = $this->markBody($periods['2026-11-01'], 5000);
        $id = $this->postJson($this->base.'/owner-settlements/pay', $body)->assertCreated()->json('data.data.id');
        $this->postJson($this->base.'/owner-settlements/pay', $body)->assertOk()->assertJsonPath('data.data.id', $id);
        $this->postJson($this->base.'/owner-settlements/pay', [...$body, 'currency' => 'USD'])->assertStatus(409);
        $this->assertSame(2, DB::table('ppv_owner_payments')->count());
        $this->assertSame('Paid', collect($this->report()['settlements'])->keyBy('starts_on')['2026-11-01']['status']);
    }

    public function test_scheduler_closes_at_india_midnight_and_catches_up_without_duplicate_records(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-29 18:29:59', 'UTC'));
        $this->sale('2026-11-25');
        $this->configureSchedule('weekly', start: '2026-11-23');
        $this->assertSame(1, DB::table('ppv_owner_periods')->count());
        $this->assertSame(0, DB::table('ppv_owner_invoices')->count());
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-29 18:30:00', 'UTC'));
        $this->artisan('ppv:owner-settlements')->assertSuccessful();
        $this->artisan('ppv:owner-settlements')->assertSuccessful();
        $this->assertSame(2, DB::table('ppv_owner_periods')->count());
        $this->assertSame(1, DB::table('ppv_owner_invoices')->count());
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-15 00:00:00', 'UTC'));
        $this->artisan('ppv:owner-settlements')->assertSuccessful();
        $this->assertSame(4, DB::table('ppv_owner_periods')->count());
        $this->assertSame(3, DB::table('ppv_owner_invoices')->count());
        $this->assertSame(0, DB::table('ppv_owner_payments')->count());
    }

    public function test_cadence_changes_apply_after_current_period_without_overlapping_or_rewriting_invoices(): void
    {
        $this->sale('2026-11-03');
        $this->configureSchedule('weekly');
        $before = DB::table('ppv_owner_periods')->orderBy('starts_on')->pluck('invoice_id', 'id')->all();
        $this->configureSchedule('monthly');
        $this->assertSame($before, DB::table('ppv_owner_periods')->orderBy('starts_on')->pluck('invoice_id', 'id')->all());
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-08 00:00:00', 'UTC'));
        $this->artisan('ppv:owner-settlements')->assertSuccessful();
        $last = DB::table('ppv_owner_periods')->orderByDesc('starts_on')->first();
        $this->assertSame('2026-12-07', $last->starts_on);
        $this->assertSame('2026-12-31', $last->ends_on);
        $this->assertSame('monthly', $last->cadence);
        $this->assertSame(0, DB::table('ppv_owner_periods')->where('starts_on', '2026-12-01')->count());
    }

    public function test_paid_on_episode_updates_parent_settlement_and_prevents_double_payment(): void
    {
        DB::table('seasons')->insert(['num' => 10, 'id' => 'season-one', 'movie_id' => '10', 'title' => 'Season']);
        DB::table('episodes')->insert(['num' => 10, 'id' => 'episode-one', 'season_id' => 'season-one', 'title' => 'Episode']);
        $this->sale('2026-11-03', ['movie_id' => 'episode-one']);
        $episode = '/api/v4/admin/catalog/ppv/episode/episode-one';
        $parent = '/api/v4/admin/catalog/ppv/parent/10';
        $this->configureSchedule(base: $episode);
        $this->configureSchedule(base: $parent);
        $period = collect($this->report(base: $episode)['settlements'])->keyBy('starts_on')['2026-11-01'];
        $this->postJson($episode.'/owner-settlements/pay', $this->markBody($period, 7000))->assertCreated();
        $parentReport = $this->report(base: $parent);
        $parentPeriod = collect($parentReport['settlements'])->keyBy('starts_on')['2026-11-01'];
        $this->assertSame('Paid', $parentPeriod['status']);
        $this->assertSame(0, $parentReport['closed_outstanding'][0]['balance_cents']);
        $this->postJson($parent.'/owner-settlements/pay', $this->markBody($parentPeriod, 7000))->assertStatus(409);
        $this->assertSame(1, DB::table('ppv_owner_payments')->count());
        $this->get('/api/v4/admin/catalog/ppv/owner-invoices/'.$parentPeriod['invoice_id'].'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_closed_invoice_is_fixed_while_late_sales_update_the_outstanding_adjustment(): void
    {
        $this->sale('2026-11-03');
        $this->configureSchedule();
        $this->sale('2026-11-20');
        $period = collect($this->report()['settlements'])->keyBy('starts_on')['2026-11-01'];
        $this->assertSame(7000, $period['invoice_totals'][0]['earned_cents']);
        $this->assertSame(14000, $period['totals'][0]['earned_cents']);
        $this->postJson($this->base.'/owner-settlements/pay', $this->markBody($period, 7000))->assertStatus(409);
        $this->postJson($this->base.'/owner-settlements/pay', $this->markBody($period, 14000))->assertCreated();
        $this->assertSame(1, DB::table('ppv_owner_invoices')->count());
    }

    public function test_schedule_waits_for_first_successful_purchase_then_catches_up_from_its_month(): void
    {
        $this->sale('2026-10-03', ['status' => 'pending']);
        $this->configureSchedule();
        $report = $this->report();
        $this->assertNull($report['schedule']['starts_on']);
        $this->assertNull($report['schedule']['next_start']);
        $this->assertCount(0, $report['settlements']);
        $this->artisan('ppv:owner-settlements')->assertSuccessful();
        $this->assertSame(0, DB::table('ppv_owner_invoices')->count());
        $this->sale('2026-11-12');
        $this->artisan('ppv:owner-settlements')->assertSuccessful();
        $report = $this->report();
        $this->assertSame('2026-11-01', $report['schedule']['starts_on']);
        $this->assertCount(2, $report['settlements']);
        $this->assertTrue(collect($report['settlements'])->every(fn ($p) => $p['status'] === 'Unpaid'));
        $this->assertSame(1, DB::table('ppv_owner_invoices')->count());
        $this->assertSame(0, DB::table('ppv_owner_payments')->count());
    }

    public function test_first_purchase_week_is_used_even_if_an_old_client_submits_another_start_date(): void
    {
        $this->sale('2026-10-03', ['status' => 'failed']);
        $this->sale('2026-11-11');
        $this->configureSchedule('weekly', start: '2026-10-01');
        $report = $this->report();
        $this->assertSame('2026-11-09', $report['schedule']['starts_on']);
        $this->assertTrue(collect($report['settlements'])->every(fn ($p) => $p['starts_on'] >= '2026-11-09'));
        $this->assertSame(7000, $report['all_time'][0]['earned_cents']);
    }

    public function test_scheduled_payment_keeps_currencies_separate(): void
    {
        $this->sale('2026-11-03');
        $this->sale('2026-11-04', ['currency' => 'USD']);
        $this->configureSchedule();
        $period = collect($this->report()['settlements'])->keyBy('starts_on')['2026-11-01'];
        $this->postJson($this->base.'/owner-settlements/pay', $this->markBody($period, 7000))->assertCreated();
        $totals = collect(collect($this->report()['settlements'])->keyBy('starts_on')['2026-11-01']['totals'])->keyBy('currency');
        $this->assertSame(0, $totals['INR']['balance_cents']);
        $this->assertSame(7000, $totals['USD']['balance_cents']);
        $this->postJson($this->base.'/owner-settlements/pay', $this->markBody($period, 7000, ['currency' => 'USD']))->assertCreated();
        $this->assertSame('Paid', collect($this->report()['settlements'])->keyBy('starts_on')['2026-11-01']['status']);
    }

    public function test_checkout_snapshot_is_saved_before_capture_and_never_exposed_in_customer_models(): void
    {
        $payment = \App\Models\New\PaymentHistory::create(['user_id' => 'viewer', 'movie_id' => 'movie-one',
            'app_payment_type' => 'ppv', 'amount' => 100, 'currency' => 'INR', 'status' => 'pending', 'transaction_id' => 'live-order']);
        $this->assertSame(7000, $payment->ppv_pricing_snapshot['owner_cents']);
        $this->assertArrayNotHasKey('ppv_pricing_snapshot', $payment->toArray());
        DB::table('movie')->update(['ppv_amount' => 200, 'ppv_owner_share_percent' => 50, 'ppv_zostream_share_percent' => 50]);
        $payment->update(['status' => 'success', 'payment_date' => '2026-11-03']);
        $this->assertSame(7000, $this->report()['totals'][0]['earned_cents']);
        $this->assertSame(10000, $this->report()['totals'][0]['collected_cents']);
    }

    public function test_legacy_purchases_are_calculated_and_payable_without_administrator_approval(): void
    {
        $this->sale('2026-11-03', ['amount' => 100, 'ppv_pricing_snapshot' => null]);
        $this->configureSchedule();
        $report = $this->report();
        $this->assertSame(7000, $report['totals'][0]['earned_cents']);
        $this->assertSame('Unpaid', $report['totals'][0]['status']);
        $this->assertSame(1, $report['totals'][0]['legacy_pricing_count']);
        $this->assertCount(0, $report['data_issues']);
        $this->assertSame(1, DB::table('ppv_owner_invoices')->count());
        $period = collect($report['settlements'])->keyBy('starts_on')['2026-11-01'];
        $this->postJson($this->base.'/owner-settlements/pay', $this->markBody($period, 7000))->assertCreated();
        DB::table('movie')->update(['ppv_amount' => 200, 'ppv_owner_share_percent' => 50]);
        $this->assertSame(7000, $this->report()['totals'][0]['earned_cents']);
        $this->assertSame('Paid', $this->report()['totals'][0]['status']);
        $this->assertSame(0, DB::table('ppv_owner_pricing_reviews')->count());
        $this->assertNull(DB::table('n_payment_histories')->value('ppv_pricing_snapshot'));
    }

    public function test_existing_legacy_calculation_and_previously_flagged_records_recover_automatically(): void
    {
        $this->sale('2026-11-03', ['amount' => 100, 'ppv_pricing_snapshot' => null]);
        $previous = ['share_basis_amount' => 100, 'content_owner_share_percent' => 70,
            'gst_amount' => 0, 'platform_fee_amount' => 0, 'share_enabled' => true];
        DB::table('ppv_owner_earnings')->insert(['source' => 'current', 'source_id' => 1, 'content_type' => 'movie', 'content_num' => 10,
            'earned_on' => '2026-11-03', 'currency' => 'INR', 'amount_cents' => 7000, 'eligible' => true,
            'pricing' => json_encode(['version' => 0, 'unverified_previous_pricing' => $previous]), 'review_reason' => 'missing_purchase_pricing']);
        DB::table('movie')->update(['ppv_amount' => 200, 'ppv_owner_share_percent' => 50]);
        $this->configureSchedule();
        $report = $this->report();
        $this->assertSame(7000, $report['totals'][0]['earned_cents']);
        $this->assertCount(0, $report['data_issues']);
        $pricing = json_decode(DB::table('ppv_owner_earnings')->value('pricing'), true);
        $this->assertSame('legacy_ledger', $pricing['origin']);
        $this->assertSame(10000, $pricing['base_cents']);
        $this->assertSame(1, DB::table('ppv_owner_invoices')->count());
    }

    public function test_same_transaction_across_sources_is_counted_once_but_different_providers_are_distinct(): void
    {
        $this->sale('2026-11-03', ['transaction_id' => 'gateway-order', 'payment_gateway' => 'razorpay']);
        DB::table('ppv_payment')->insert(['movie_id' => '10', 'amount_paid' => 80, 'purchase_date' => '2026-11-03',
            'payment_id' => 'gateway-order', 'pg' => 'Razorpay', 'ppv_pricing_snapshot' => $this->fixturePricingSnapshot()]);
        $report = $this->report();
        $this->assertSame(7000, $report['totals'][0]['earned_cents']);
        $this->assertSame(8000, $report['totals'][0]['collected_cents']);
        $this->assertSame(1, $report['totals'][0]['purchase_count']);
        $scope = app(PpvOwnerLedger::class)->scope('movie', 'movie-one');
        $statement = app(PpvOwnerLedger::class)->statement(app(PpvOwnerLedger::class)->earnings($scope), '2026-11-01', '2026-11-30', false);
        $this->assertSame(1, $statement['sales_count']);
        $this->assertSame(1, DB::table('ppv_owner_earnings')->where('excluded_reason', 'duplicate_transaction')->count());
        $this->getJson('/api/v4/admin/catalog/ppv/purchases?type=movie&id=movie-one')->assertOk()->assertJsonPath('data.summary.purchase_count', 1)->assertJsonPath('data.data.total', 1);
        $this->get('/ppv/movie/movie-one')->assertOk()->assertViewHas('summary', fn ($s) => $s['purchases'] === 1 && $s['currencies']['INR'] === 80);
        $this->sale('2026-11-03', ['transaction_id' => 'gateway-order', 'payment_gateway' => 'phonepe']);
        $this->assertSame(14000, $this->report()['totals'][0]['earned_cents']);
    }

    public function test_purchase_search_filters_current_and_legacy_payments_by_uid_or_username(): void
    {
        DB::table('user')->insert(['uid' => 'viewer', 'username' => 'zoviewer']);
        $this->sale('2026-11-03', ['transaction_id' => 'current-sale']);
        DB::table('ppv_payment')->insert(['movie_id' => '10', 'user_id' => 'viewer', 'amount_paid' => 80,
            'purchase_date' => '2026-11-04', 'created_at' => '2026-11-04', 'payment_id' => 'legacy-sale',
            'ppv_pricing_snapshot' => $this->fixturePricingSnapshot()]);
        $this->sale('2026-11-05', ['user_id' => 'someone-else', 'transaction_id' => 'other-sale']);
        $url = '/api/v4/admin/catalog/ppv/purchases?type=movie&id=movie-one';

        DB::enableQueryLog();
        foreach (['viewer', '@zoviewer', 'zoview'] as $term) {
            $response = $this->getJson($url.'&'.http_build_query(['user_id' => $term]))
                ->assertOk()->assertJsonPath('data.summary.purchase_count', 2)
                ->assertJsonPath('data.summary.total_amount', 160)
                ->assertJsonPath('data.data.total', 2);
            $this->assertEqualsCanonicalizing(['current', 'legacy'], array_column($response->json('data.data.data'), 'source'));
            $this->assertSame(['viewer'], array_values(array_unique(array_column($response->json('data.data.data'), 'user_id'))));
        }
        // A column-to-column UID subquery fails on mixed legacy MySQL collations.
        foreach (DB::getQueryLog() as $query) {
            if (str_contains($query['query'], 'n_payment_histories') || str_contains($query['query'], 'ppv_payment')) {
                $this->assertStringNotContainsString('from "user"', $query['query']);
            }
        }
        DB::disableQueryLog();

        $this->getJson($url.'&user_id=nonexistent')->assertOk()
            ->assertJsonPath('data.summary.purchase_count', 0)->assertJsonPath('data.data.total', 0);
        $this->getJson($url)->assertOk()->assertJsonPath('data.summary.purchase_count', 3);
    }

    public function test_purchase_device_filter_applies_to_both_sources_totals_and_pagination(): void
    {
        $this->sale('2026-11-03', ['device_type' => 'tv']);
        $this->sale('2026-11-04', ['device_type' => 'mobile']);
        DB::table('ppv_payment')->insert(['movie_id' => '10', 'platform' => 'tv', 'amount_paid' => 80,
            'purchase_date' => '2026-11-05', 'created_at' => '2026-11-05',
            'ppv_pricing_snapshot' => $this->fixturePricingSnapshot()]);
        $url = '/api/v4/admin/catalog/ppv/purchases?type=movie&id=movie-one&device_type=tv&per_page=1';
        $this->getJson($url)->assertOk()->assertJsonPath('data.summary.purchase_count', 2)
            ->assertJsonPath('data.summary.total_amount', 160)->assertJsonPath('data.summary.currency_totals.0.purchase_count', 2)
            ->assertJsonPath('data.data.total', 2)->assertJsonPath('data.data.last_page', 2)
            ->assertJsonPath('data.data.data.0.source', 'legacy')->assertJsonPath('data.data.data.0.device_type', 'tv');
        $this->getJson($url.'&page=2')->assertOk()->assertJsonPath('data.data.data.0.source', 'current');
        $this->getJson(str_replace('device_type=tv', 'device_type=desktop', $url))->assertOk()->assertJsonPath('data.data.total', 0);
        $this->getJson(str_replace('device_type=tv', 'device_type=invalid', $url))->assertUnprocessable();
    }

    public function test_purchase_details_report_recorded_and_legacy_expiry_without_inventing_access(): void
    {
        DB::table('user')->insert(['uid' => 'viewer', 'username' => 'zoviewer', 'auth_phone' => '9876543210']);
        $this->sale('2026-12-03', ['transaction_id' => 'active', 'device_type' => 'tv', 'expiry_date' => now()->addDay()]);
        $this->sale('2026-12-02', ['transaction_id' => 'boundary', 'expiry_date' => now()]);
        $this->sale('2026-12-01', ['transaction_id' => 'unknown']);
        foreach ([['legacy-active', '2026-12-01', 7], ['legacy-expired', '2026-11-01', 7], ['legacy-unknown', '2026-12-01', null]] as [$transaction, $date, $days]) {
            DB::table('ppv_payment')->insert(['movie_id' => '10', 'user_id' => 'viewer', 'payment_id' => $transaction,
                'amount_paid' => 80, 'purchase_date' => $date, 'created_at' => $date, 'rental_period' => $days,
                'ppv_pricing_snapshot' => $this->fixturePricingSnapshot()]);
        }
        $rows = collect($this->getJson('/api/v4/admin/catalog/ppv/purchases?type=movie&id=movie-one')->assertOk()->json('data.data.data'))->keyBy('transaction_id');
        $this->assertSame('active', $rows['active']['access']['status']);
        $this->assertSame(86400, $rows['active']['access']['remaining_seconds']);
        $this->assertSame('expired', $rows['boundary']['access']['status']);
        $this->assertSame(0, $rows['boundary']['access']['remaining_seconds']);
        $this->assertSame('unknown', $rows['unknown']['access']['status']);
        $this->assertNull($rows['unknown']['access']['expires_at']);
        $this->assertSame('active', $rows['legacy-active']['access']['status']);
        $this->assertSame(\Carbon\Carbon::parse('2026-12-08')->toIso8601String(), $rows['legacy-active']['access']['expires_at']);
        $this->assertSame('expired', $rows['legacy-expired']['access']['status']);
        $this->assertSame('unknown', $rows['legacy-unknown']['access']['status']);
        $this->assertSame('zoviewer', $rows['active']['user']['username']);
        $this->assertSame('9876543210', $rows['active']['user']['auth_phone']);
        $this->assertArrayNotHasKey('ppv_pricing_snapshot', $rows['active']);
    }

    public function test_new_duplicate_does_not_erase_or_move_an_existing_owner_payment(): void
    {
        DB::table('ppv_payment')->insert(['movie_id' => '10', 'amount_paid' => 80, 'purchase_date' => '2026-11-03',
            'payment_id' => 'paid-order', 'ppv_pricing_snapshot' => $this->fixturePricingSnapshot()]);
        $this->postJson($this->base.'/owner-payments', $this->payment())->assertCreated();
        $earningId = DB::table('ppv_owner_allocations')->value('earning_id');
        $this->sale('2026-11-03', ['transaction_id' => 'paid-order']);
        $report = $this->report();
        $this->assertSame(7000, $report['totals'][0]['earned_cents']);
        $this->assertSame(5000, $report['totals'][0]['paid_cents']);
        $this->assertSame(2000, $report['totals'][0]['balance_cents']);
        $this->assertSame($earningId, DB::table('ppv_owner_allocations')->value('earning_id'));
        $this->assertSame(1, DB::table('ppv_owner_payments')->count());
    }

    public function test_free_admin_grants_are_excluded_but_genuine_full_subscription_discounts_keep_owner_share(): void
    {
        $this->sale('2026-11-03', ['amount' => 0, 'payment_gateway' => 'admin_grant']);
        $this->configureSchedule();
        $report = $this->report();
        $this->assertSame(0, $report['all_time'][0]['earned_cents']);
        $this->assertNull($report['schedule']['starts_on']);
        $this->assertSame(0, DB::table('ppv_owner_invoices')->count());
        $this->sale('2026-11-04', ['amount' => 0, 'payment_gateway' => 'razorpay', 'transaction_id' => 'fully-discounted-order']);
        $report = $this->report();
        $this->assertSame(7000, $report['totals'][0]['earned_cents']);
        $this->assertSame(-7000, $report['totals'][0]['zostream_cents']);
    }

    public function test_foreign_currency_still_uses_native_payment_data_instead_of_relabeling_inr(): void
    {
        $this->sale('2026-11-03', ['currency' => 'USD', 'amount' => 2, 'ppv_pricing_snapshot' => null]);
        $this->assertCount(1, $this->report()['data_issues']);
        $this->assertSame('Data issue', $this->report()['totals'][0]['status']);
        $native = app(PpvPurchasePricing::class)->make('movie', 10, 'USD', 200, 7000, 0, 0, 200, true, 'checkout');
        DB::table('n_payment_histories')->update(['ppv_pricing_snapshot' => json_encode($native)]);
        $this->assertSame(140, $this->report()['totals'][0]['earned_cents']);
        $this->assertCount(0, $this->report()['data_issues']);
    }

    public function test_paise_rounding_conserves_the_collected_amount_in_preview_ledger_and_public_report(): void
    {
        DB::table('movie')->update(['ppv_amount' => '0.05', 'ppv_owner_share_percent' => 50, 'ppv_zostream_share_percent' => 50]);
        $this->sale('2026-11-03', ['amount' => '0.05']);
        $this->sale('2026-11-04', ['amount' => '0.05']);
        $preview = app(\App\Services\PpvPricingService::class)->priceBreakdown(\App\Models\MovieModel::first(), 0.05);
        $this->assertSame(0.03, $preview['content_owner_share_amount']);
        $this->assertSame(0.02, $preview['zostream_share_amount']);
        $totals = $this->report()['totals'][0];
        $this->assertSame(6, $totals['earned_cents']);
        $this->assertSame(4, $totals['zostream_cents']);
        $this->assertSame($totals['collected_cents'], $totals['earned_cents'] + $totals['zostream_cents'] + $totals['gst_cents'] + $totals['platform_fee_cents']);
        $this->get('/ppv/movie/movie-one')->assertOk()->assertViewHas('shareTotals', fn ($s) => $s[0]['content_owner_share'] === 0.06 && $s[0]['zostream_share'] === 0.04);
    }

    public function test_manual_pricing_approval_endpoint_is_removed(): void
    {
        $this->postJson($this->base.'/owner-pricing/1/review', [])->assertNotFound();
        $this->assertSame(0, DB::table('ppv_owner_pricing_reviews')->count());
    }

    public function test_actual_billing_order_keeps_its_quote_when_catalog_changes_during_gateway_creation(): void
    {
        Schema::create('n_subscriptions', function (Blueprint $t) {
            $t->id();
            $t->string('user_id');
            $t->unsignedInteger('plan_id');
            $t->boolean('is_active');
            $t->dateTime('start_at');
            $t->dateTime('end_at');
            $t->string('expiry_mode')->nullable();
        });
        $razorpay = \Mockery::mock(\App\Http\Controllers\RazorpayController::class);
        $razorpay->shouldReceive('createOrder')->once()->andReturnUsing(function () {
            DB::table('movie')->update(['ppv_amount' => 200, 'ppv_owner_share_percent' => 50, 'ppv_zostream_share_percent' => 50]);

            return response()->json(['ok' => true, 'order' => ['id' => 'quote-race-order']]);
        });
        $subscriptions = new \App\Http\Controllers\New\SubscriptionController($razorpay, \Mockery::mock(\App\Http\Controllers\NewStreamController::class));
        $billing = new \App\Http\Controllers\Api\V4\BillingController($subscriptions, \Mockery::mock(\App\Http\Controllers\New\PaymentController::class));
        $request = \Illuminate\Http\Request::create('/billing', 'POST', ['auth_user_id' => 'viewer', 'movie_id' => 'movie-one',
            'app_payment_type' => 'ppv', 'amount' => 100, 'currency' => 'INR', 'payment_gateway' => 'razorpay']);
        $response = $billing->createSubscription($request);
        $this->assertSame(201, $response->getStatusCode());
        $snapshot = json_decode(DB::table('n_payment_histories')->value('ppv_pricing_snapshot'), true);
        $this->assertSame(10000, $snapshot['base_cents']);
        $this->assertSame(7000, $snapshot['owner_cents']);
        $this->assertStringNotContainsString('ppv_pricing_snapshot', $response->getContent());
    }

    public function test_fixing_previously_double_counted_sources_keeps_paid_records_and_exposes_the_credit(): void
    {
        $this->sale('2026-11-03', ['transaction_id' => 'actual-order']);
        DB::table('ppv_payment')->insert(['movie_id' => '10', 'amount_paid' => 80, 'purchase_date' => '2026-11-03',
            'payment_id' => 'old-distinct-order', 'ppv_pricing_snapshot' => $this->fixturePricingSnapshot()]);
        $this->postJson($this->base.'/owner-payments', $this->payment(['amount' => '140.00']))->assertCreated();
        DB::table('ppv_payment')->update(['payment_id' => 'actual-order']);
        $totals = $this->report()['totals'][0];
        $this->assertSame(7000, $totals['earned_cents']);
        $this->assertSame(14000, $totals['paid_cents']);
        $this->assertSame(-7000, $totals['balance_cents']);
        $this->assertSame('Credit', $totals['status']);
        $this->assertSame(1, DB::table('ppv_owner_payments')->count());
        $this->assertSame(14000, (int) DB::table('ppv_owner_allocations')->sum('amount_cents'));
    }

    public function test_legacy_temp_payment_preserves_paise_and_its_checkout_snapshot(): void
    {
        Schema::create('temp_payments', function (Blueprint $t) {
            $t->id();
            foreach (['user_id', 'user_mail', 'transaction_id', 'device_type', 'payment_type', 'pg', 'content_id', 'plan'] as $column) {
                $t->string($column)->nullable();
            }
            $t->decimal('amount', 12, 2);
            $t->decimal('total_pay', 12, 2);
            $t->integer('subscription_period');
            $t->dateTime('created_at');
            $t->json('ppv_pricing_snapshot')->nullable();
        });
        DB::table('movie')->update(['ppv_amount' => '0.05', 'ppv_owner_share_percent' => 50, 'ppv_zostream_share_percent' => 50]);
        config(['app.api_key' => 'test-key']);
        $request = \Illuminate\Http\Request::create('/temp-payment', 'POST', ['uid' => 'viewer', 'amount' => '0.05', 'total_pay' => '0.05',
            'transaction_id' => 'legacy-paise', 'device_type' => 'mobile', 'payment_type' => 'PPV', 'subscription_period' => 7,
            'pg' => 'razorpay', 'content_id' => 'movie-one', 'plan' => 'PPV']);
        $request->headers->set('X-Api-Key', 'test-key');
        $this->assertSame(201, app(\App\Http\Controllers\TempPayment::class)->storeTempPayment($request)->getStatusCode());
        $pending = \App\Models\TempPaymentModel::first();
        $this->assertSame('0.05', $pending->total_pay);
        $this->assertSame(3, $pending->ppv_pricing_snapshot['owner_cents']);
        $this->assertArrayNotHasKey('ppv_pricing_snapshot', $pending->toArray());
    }

    public function test_genuine_transaction_conflicts_recover_when_source_data_is_corrected(): void
    {
        $this->sale('2026-11-03', ['amount' => 100, 'transaction_id' => 'conflicting-order']);
        $other = app(PpvPurchasePricing::class)->make('movie', 10, 'INR', 20000, 5000, 0, 0, 10000, true, 'checkout');
        DB::table('ppv_payment')->insert(['movie_id' => '10', 'amount_paid' => 100, 'purchase_date' => '2026-11-03',
            'payment_id' => 'conflicting-order', 'ppv_pricing_snapshot' => json_encode($other)]);
        $report = $this->report();
        $this->assertSame(0, $report['totals'][0]['earned_cents']);
        $this->assertCount(1, $report['data_issues']);
        $this->assertSame('Data issue', $report['totals'][0]['status']);
        $this->postJson($this->base.'/owner-payments', $this->payment())->assertStatus(409);
        DB::table('ppv_payment')->update(['ppv_pricing_snapshot' => $this->fixturePricingSnapshot('movie-one', 'INR', 10000)]);
        $this->assertSame(7000, $this->report()['totals'][0]['earned_cents']);
        $this->assertCount(0, $this->report()['data_issues']);
    }

    public function test_legacy_price_differences_keep_the_existing_owner_basis_and_balance_to_actual_collection(): void
    {
        $this->sale('2026-11-03', ['amount' => 250, 'ppv_pricing_snapshot' => null]);
        $totals = $this->report()['totals'][0];
        $this->assertSame(7000, $totals['earned_cents']);
        $this->assertSame(18000, $totals['zostream_cents']);
        $this->assertSame(15000, $totals['price_adjustment_cents']);
        $this->assertSame(0, $totals['discount_cents']);
        $this->assertCount(0, $this->report()['data_issues']);
        $this->assertSame(25000, $totals['earned_cents'] + $totals['zostream_cents'] + $totals['gst_cents'] + $totals['platform_fee_cents']);
    }

    public function test_gst_platform_fee_and_subscription_discount_do_not_reduce_original_owner_share(): void
    {
        $pricing = app(PpvPurchasePricing::class)->make('movie', 10, 'INR', 10000, 7000, 1800, 500, 10300, true, 'checkout');
        $this->sale('2026-11-03', ['amount' => 103, 'ppv_pricing_snapshot' => json_encode($pricing)]);
        $totals = $this->report()['totals'][0];
        $this->assertSame(7000, $totals['earned_cents']);
        $this->assertSame(1000, $totals['zostream_cents']);
        $this->assertSame(2000, $totals['discount_cents']);
        $this->assertSame(1800, $totals['gst_cents']);
        $this->assertSame(500, $totals['platform_fee_cents']);
        $this->assertSame(10300, $totals['earned_cents'] + $totals['zostream_cents'] + $totals['gst_cents'] + $totals['platform_fee_cents']);
    }
}
