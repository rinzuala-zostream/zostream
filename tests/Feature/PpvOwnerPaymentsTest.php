<?php

namespace Tests\Feature;

use App\Models\SessionTokenModel;
use App\Services\PpvOwnerLedger;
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
                if ($table === 'n_payment_histories') {
                    $t->string('app_payment_type')->default('ppv');
                    $t->string('status')->default('success');
                    $t->decimal('amount')->default(80);
                    $t->dateTime('payment_date')->nullable();
                } else {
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
        DB::table('movie')->insert(['num' => 10, 'id' => 'movie-one', 'title' => 'PPV movie']);
        $this->withHeaders(['Authorization' => 'Bearer owner-admin-token', 'X-Client-Platform' => 'admin', 'X-Client-Version' => 'test']);
    }

    private function sale(string $date, array $extra = []): void
    {
        DB::table('n_payment_histories')->insert([...['movie_id' => 'movie-one', 'payment_date' => $date, 'created_at' => $date], ...$extra]);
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
        $this->assertSame(2000, $this->report()['totals'][0]['balance_cents']);
        $pdf = $this->get('/api/v4/admin/catalog/ppv/owner-invoices/'.$invoiceId.'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertCount(1, $this->report()['invoices']);
    }

    public function test_india_boundaries_legacy_fallback_currencies_and_refunds(): void
    {
        $this->sale('2026-10-31 18:30:00'); // November 1 in India.
        $this->sale('2026-10-31 18:29:59');
        $this->sale('2026-11-30 18:30:00'); // December 1 in India.
        $this->sale('2026-11-04', ['currency' => 'USD']);
        $this->sale('2026-11-04', ['status' => 'failed']);
        DB::table('ppv_payment')->insert(['movie_id' => '10', 'created_at' => '2026-11-04', 'currency' => 'INR']);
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
        DB::table('n_payment_histories')->insert(['movie_id' => 'movie-one']);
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
}
