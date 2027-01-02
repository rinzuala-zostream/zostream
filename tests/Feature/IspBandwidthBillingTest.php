<?php

namespace Tests\Feature;

use App\Isp\Models\BandwidthInvoice;
use App\Isp\Models\Branch;
use App\Isp\Models\Customer;
use App\Isp\Models\Package;
use App\Isp\Models\User;
use App\Isp\Services\BandwidthBillingService;
use App\Isp\Services\MikroTikService;
use App\Isp\Services\RadiusService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class IspBandwidthBillingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->mock(\App\Isp\Services\ZoStreamSubscriptionService::class)
            ->shouldReceive('activateComplimentaryAccess')->andReturn([]);
        $this->app->make(\App\Isp\Services\ZoStreamSubscriptionService::class)
            ->shouldReceive('phoneWarning')->andReturn(null);
        $this->travelTo(now()->setDate(2026, 11, 1)->startOfDay());
        Schema::create('branches', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('router_id')->nullable();
            $table->decimal('operator_percentage')->nullable();
            $table->decimal('ott_deduction')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('isp_users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->string('role');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->rememberToken();
            $table->timestamps();
        });
        Schema::create('customers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('router_id')->nullable();
            $table->unsignedBigInteger('package_id')->nullable();
            $table->string('name');
            $table->string('username')->unique();
            $table->text('password');
            $table->string('status')->default('active');
            $table->date('expires_at')->nullable();
            $table->string('phone')->nullable();
            $table->string('address')->nullable();
            $table->string('router_device_condition')->default('old');
            $table->string('aadhaar_front_path')->nullable();
            $table->string('aadhaar_back_path')->nullable();
            $table->string('mikrotik_id')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
        });
        Schema::create('routers', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('packages', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->decimal('price')->default(100);
            $table->string('rate_limit')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('branch_package', function (Blueprint $table): void {
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('package_id');
            $table->timestamps();
        });
        foreach (['radcheck', 'radreply'] as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->id();
                $table->string('username');
                $table->string('attribute');
                $table->string('op');
                $table->string('value');
            });
        }
        (require database_path('migrations/2026_11_19_000001_add_bandwidth_billing.php'))->up();
        (require database_path('migrations/2026_11_19_000002_add_bandwidth_invoice_whatsapp_delivery.php'))->up();
        (require database_path('migrations/2026_12_29_000001_add_isp_partner_sharing.php'))->up();
        (require database_path('migrations/2027_01_02_000001_allow_isp_renewals_with_same_expiry.php'))->up();
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function branch(array $attributes = []): Branch
    {
        return Branch::create($attributes + [
            'name' => 'Bandwidth branch', 'billing_type' => 'bandwidth_only', 'bandwidth_mbps' => 1200,
            'bandwidth_rate' => 70, 'bandwidth_gst' => 18, 'bandwidth_due_day' => 10, 'bandwidth_started_at' => '2026-10-05',
        ]);
    }

    private function customer(Branch $branch, array $attributes = []): Customer
    {
        return Customer::withoutEvents(fn () => Customer::create($attributes + [
            'branch_id' => $branch->id, 'name' => 'Subscriber', 'username' => 'subscriber-'.uniqid(),
            'password' => 'ppp-secret', 'status' => 'active', 'expires_at' => '2027-01-31',
            'aadhaar_front_path' => 'front.jpg', 'aadhaar_back_path' => 'back.jpg', 'router_device_condition' => 'old',
        ]));
    }

    private function user(?Branch $branch = null): User
    {
        return User::create([
            'name' => 'Panel user', 'email' => uniqid().'@example.test', 'password' => 'password123',
            'role' => $branch ? 'branch_operator' : 'admin', 'branch_id' => $branch?->id, 'is_active' => true,
        ]);
    }

    public function test_monthly_invoice_calculation_snapshot_and_idempotent_catchup(): void
    {
        $branch = $this->branch();
        $billing = app(BandwidthBillingService::class);
        $this->assertSame(1, $billing->generate($branch));
        $invoice = BandwidthInvoice::firstOrFail();
        $this->assertSame('2026-10-01', $invoice->billing_month->toDateString());
        $this->assertSame('2026-11-01', $invoice->issued_on->toDateString());
        $this->assertSame('2026-11-10', $invoice->due_date->toDateString());
        $this->assertSame('84000.00', $invoice->subtotal);
        $this->assertSame('15120.00', $invoice->gst_amount);
        $this->assertSame('99120.00', $invoice->total);
        $branch->update(['bandwidth_rate' => 90]);
        $this->assertSame(0, $billing->generate($branch));
        $this->assertSame('99120.00', $invoice->fresh()->total);
        $this->travelTo(now()->setDate(2027, 1, 1));
        $this->assertSame(2, $billing->generate($branch));
        $this->assertSame(3, BandwidthInvoice::count());
    }

    public function test_first_invoice_starts_next_month_and_short_month_due_date_is_clamped(): void
    {
        $branch = $this->branch(['bandwidth_started_at' => '2027-01-20', 'bandwidth_due_day' => 31]);
        $billing = app(BandwidthBillingService::class);
        $this->travelTo(now()->setDate(2027, 1, 31));
        $this->assertSame(0, $billing->generate($branch));
        $this->travelTo(now()->setDate(2027, 2, 1));
        $this->assertSame(1, $billing->generate($branch));
        $this->assertSame('2027-02-28', BandwidthInvoice::firstOrFail()->due_date->toDateString());
    }

    public function test_due_date_blocks_every_customer_and_editing_or_renewing_cannot_bypass_it(): void
    {
        $branch = $this->branch();
        DB::table('routers')->insert(['id' => 1, 'name' => 'Router']);
        $customer = $this->customer($branch, ['router_id' => 1]);
        $other = $this->customer($branch, ['router_id' => 1, 'status' => 'suspended']);
        $mikrotik = Mockery::mock(MikroTikService::class);
        $mikrotik->shouldReceive('disconnectPppUsers')->once()->andReturnUsing(function ($router, $usernames) use ($customer, $other): int {
            $this->assertEqualsCanonicalizing([$customer->username, $other->username], $usernames);
            foreach ([$customer, $other] as $subscriber) {
                $this->assertDatabaseHas('radcheck', ['username' => $subscriber->username, 'attribute' => 'Auth-Type', 'value' => 'Reject']);
            }

            return 2;
        });
        $this->app->instance(MikroTikService::class, $mikrotik);
        $billing = app(BandwidthBillingService::class);
        $billing->generate($branch);
        $this->travelTo(now()->setDate(2026, 11, 10)->endOfDay());
        $this->assertFalse($branch->hasOverdueBandwidthInvoice());
        $this->travelTo(now()->setDate(2026, 11, 11)->startOfDay());
        $this->artisan('isp:bandwidth-billing')->assertSuccessful();
        foreach ([$customer, $other] as $subscriber) {
            $this->assertDatabaseHas('radcheck', ['username' => $subscriber->username, 'attribute' => 'Auth-Type', 'value' => 'Reject']);
        }
        $this->assertSame('active', $customer->fresh()->status);
        $customer->update(['expires_at' => '2027-12-31']);
        $this->assertFalse(app(RadiusService::class)->syncCustomer($customer, false)['active']);
        $this->assertDatabaseMissing('radcheck', ['username' => $customer->username, 'attribute' => 'Cleartext-Password']);
        // A second scheduler run does not repeatedly disconnect successfully blocked customers.
        $this->artisan('isp:bandwidth-billing')->assertSuccessful();
    }

    public function test_paid_is_admin_only_idempotent_and_restores_only_eligible_customers(): void
    {
        $branch = $this->branch();
        $customer = $this->customer($branch);
        $suspended = $this->customer($branch, ['status' => 'suspended']);
        $expired = $this->customer($branch, ['expires_at' => '2026-10-01']);
        $billing = app(BandwidthBillingService::class);
        $billing->generate($branch);
        $this->travelTo(now()->setDate(2026, 11, 11));
        $billing->reconcile($branch);
        $invoice = BandwidthInvoice::firstOrFail();
        $operator = $this->user($branch);
        $this->actingAs($operator, 'isp')->post(route('isp.bandwidth-invoices.paid', $invoice))->assertForbidden();
        $admin = $this->user();
        $this->actingAs($admin, 'isp')->post(route('isp.bandwidth-invoices.paid', $invoice), ['payment_reference' => 'BANK-123'])->assertRedirect()->assertSessionHas('success');
        $this->assertDatabaseHas('radcheck', ['username' => $customer->username, 'attribute' => 'Cleartext-Password']);
        foreach ([$suspended, $expired] as $subscriber) {
            $this->assertDatabaseHas('radcheck', ['username' => $subscriber->username, 'attribute' => 'Auth-Type', 'value' => 'Reject']);
        }
        $paidAt = $invoice->fresh()->paid_at;
        $this->travel(1)->hours();
        $this->post(route('isp.bandwidth-invoices.paid', $invoice), ['payment_reference' => 'RETRY'])->assertRedirect();
        $this->assertTrue($paidAt->eq($invoice->fresh()->paid_at));
        $this->assertSame('BANK-123', $invoice->fresh()->payment_reference);
        $this->assertSame($admin->id, $invoice->fresh()->paid_by);
    }

    public function test_one_paid_invoice_does_not_unblock_another_overdue_invoice(): void
    {
        $branch = $this->branch(['bandwidth_started_at' => '2026-09-01']);
        $this->customer($branch);
        $billing = app(BandwidthBillingService::class);
        $billing->generate($branch);
        $this->travelTo(now()->setDate(2026, 11, 11));
        $billing->reconcile($branch);
        $invoice = BandwidthInvoice::firstOrFail();
        $this->actingAs($this->user(), 'isp')->post(route('isp.bandwidth-invoices.paid', $invoice))->assertRedirect();
        $this->assertTrue($branch->hasOverdueBandwidthInvoice());
        $this->assertSame(0, DB::table('radcheck')->where('attribute', 'Cleartext-Password')->count());
    }

    public function test_operators_can_only_read_their_own_invoices_and_cannot_change_due_dates(): void
    {
        $branch = $this->branch();
        app(BandwidthBillingService::class)->generate($branch);
        $invoice = BandwidthInvoice::firstOrFail();
        $this->actingAs($this->user($branch), 'isp')->get(route('isp.bandwidth-invoices.index'))->assertOk()->assertSee($invoice->number());
        $this->get(route('isp.bandwidth-invoices.show', $invoice))->assertOk()->assertDontSee('Mark as Paid');
        $this->put(route('isp.bandwidth-invoices.update', $invoice), ['due_date' => '2026-12-01'])->assertForbidden();
        $other = $this->branch(['name' => 'Other']);
        $this->actingAs($this->user($other), 'isp')->get(route('isp.bandwidth-invoices.show', $invoice))->assertForbidden();
        $this->get(route('isp.bandwidth-invoices.index'))->assertOk()->assertDontSee($invoice->number());
    }

    public function test_customer_expiry_and_activation_without_payment_are_bandwidth_only(): void
    {
        DB::table('routers')->insert(['id' => 1, 'name' => 'Router']);
        DB::table('packages')->insert(['id' => 1, 'name' => 'Plan']);
        foreach (['bandwidth_only', 'standard'] as $type) {
            $branch = $this->branch(['name' => $type, 'billing_type' => $type]);
            $customer = $this->customer($branch, ['router_id' => 1, 'package_id' => 1, 'status' => 'suspended', 'expires_at' => '2026-10-01']);
            $response = $this->actingAs($this->user($branch), 'isp')->put(route('isp.customers.update', $customer), [
                'name' => 'Renewed', 'branch_id' => $branch->id, 'package_id' => 1, 'username' => $customer->username,
                'status' => 'active', 'expires_at' => '2027-02-01', 'router_device_condition' => 'old',
            ])->assertRedirect();
            if ($type === 'bandwidth_only') {
                $response->assertSessionHasNoErrors();
            } else {
                $response->assertSessionHasErrors(['expires_at']);
            }
            $this->assertSame($type === 'bandwidth_only' ? '2027-02-01' : '2026-10-01', $customer->fresh()->expires_at->toDateString());
            if ($type === 'bandwidth_only') {
                $this->assertDatabaseHas('radcheck', ['username' => $customer->username, 'attribute' => 'Cleartext-Password']);
            }
        }
    }

    public function test_branch_form_and_creation_store_bandwidth_rules_without_share(): void
    {
        $this->actingAs($this->user(), 'isp')->get(route('isp.branches.create'))->assertOk()->assertSee('Bandwidth Only');
        $this->post(route('isp.branches.store'), [
            'name' => 'New branch', 'billing_type' => 'bandwidth_only', 'bandwidth_mbps' => 1200, 'bandwidth_rate' => 70,
            'bandwidth_gst' => 18, 'bandwidth_due_day' => 15, 'operator_percentage' => 80, 'is_active' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $branch = Branch::firstOrFail();
        $this->assertNull($branch->operator_percentage);
        $this->assertSame('2026-11-01', $branch->bandwidth_started_at->toDateString());
        $this->get(route('isp.branches.index'))->assertOk();
        $this->get(route('isp.users.create'))->assertOk()->assertSee('Bandwidth Only');
    }

    public function test_failed_disconnect_is_retried_and_standard_branches_are_untouched(): void
    {
        $branch = $this->branch();
        DB::table('routers')->insert(['id' => 1, 'name' => 'Router']);
        $customer = $this->customer($branch, ['router_id' => 1]);
        $standard = $this->branch(['name' => 'Standard', 'billing_type' => 'standard']);
        $normalCustomer = $this->customer($standard);
        $this->travelTo(now()->setDate(2026, 11, 11));
        $mikrotik = Mockery::mock(MikroTikService::class);
        $mikrotik->shouldReceive('disconnectPppUsers')->once()->andThrow(new \RuntimeException('Router offline'));
        $this->app->instance(MikroTikService::class, $mikrotik);
        $this->artisan('isp:bandwidth-billing')->assertFailed();
        $this->assertNull($customer->fresh()->bandwidth_access_blocked);
        $this->assertDatabaseHas('radcheck', ['username' => $customer->username, 'value' => 'Reject']);
        $retry = Mockery::mock(MikroTikService::class);
        $retry->shouldReceive('disconnectPppUsers')->once()->andReturn(1);
        $this->app->instance(MikroTikService::class, $retry);
        $this->artisan('isp:bandwidth-billing')->assertSuccessful();
        $this->assertEquals(1, $customer->fresh()->bandwidth_access_blocked);
        $this->assertNull($normalCustomer->fresh()->bandwidth_access_blocked);
        $this->assertSame(0, $standard->bandwidthInvoices()->count());
    }

    public function test_bandwidth_customer_payments_have_no_operator_commission(): void
    {
        $branch = $this->branch(['operator_percentage' => 80, 'ott_deduction' => 50]);
        $customer = $this->customer($branch);
        $package = new Package(['price' => 1000]);
        $controller = app(\App\Isp\Http\Controllers\PaymentController::class);
        $method = new \ReflectionMethod($controller, 'paymentAmounts');
        $amounts = $method->invoke($controller, $customer, $package);
        $this->assertSame(0.0, $amounts['commission']);
        $this->assertEquals(0, $amounts['operator_percentage']);
        $this->assertEquals(1000, $amounts['payable']);
    }

    public function test_admin_user_form_saves_shared_branch_bandwidth_settings(): void
    {
        $branch = $this->branch(['billing_type' => 'standard', 'operator_percentage' => 20]);
        $this->actingAs($this->user(), 'isp')->post(route('isp.users.store'), [
            'name' => 'Bandwidth operator', 'email' => 'bandwidth@example.test', 'phone' => '+91 98765 43210', 'password' => 'password123',
            'password_confirmation' => 'password123', 'role' => 'bandwidth_only', 'branch_id' => $branch->id,
            'is_active' => 1, 'bandwidth_mbps' => 1200,
            'bandwidth_rate' => 70, 'bandwidth_gst' => 18, 'bandwidth_due_day' => 12,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($branch->fresh()->isBandwidthOnly());
        $this->assertNull($branch->fresh()->operator_percentage);
        $this->assertSame('70.00', $branch->fresh()->bandwidth_rate);
        $operator = User::where('email', 'bandwidth@example.test')->firstOrFail();
        $this->assertSame($branch->id, $operator->branch_id);
        $this->assertTrue($operator->isBranchOperator());
        $this->assertFalse($operator->isAdmin());
        $this->assertSame('bandwidth_only', $operator->panelRole());
        $this->get(route('isp.users.edit', $operator))->assertOk()->assertSee('1200.00')->assertDontSee('Operator type')->assertSee('value="bandwidth_only" selected', false);
        $this->get(route('isp.users.index'))->assertOk()->assertSee('Bandwidth Only');
        $this->put(route('isp.users.update', $operator), [
            'name' => 'Updated bandwidth operator', 'email' => $operator->email, 'phone' => '9876543210',
            'role' => 'bandwidth_only', 'branch_id' => $branch->id, 'is_active' => 1,
            'bandwidth_mbps' => 1200, 'bandwidth_rate' => 70, 'bandwidth_gst' => 18, 'bandwidth_due_day' => 12,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Updated bandwidth operator', $operator->fresh()->name);
        $this->assertSame('919876543210', $operator->fresh()->phone);
        $this->assertSame('bandwidth_only', $operator->fresh()->panelRole());
        $this->assertSame('2026-11-01', $branch->fresh()->bandwidth_started_at->toDateString());
    }

    public function test_extending_due_date_restores_access_and_shortening_it_blocks_again(): void
    {
        $branch = $this->branch();
        $customer = $this->customer($branch);
        $billing = app(BandwidthBillingService::class);
        $billing->generate($branch);
        $this->travelTo(now()->setDate(2026, 11, 11));
        $billing->reconcile($branch);
        $invoice = BandwidthInvoice::firstOrFail();
        $this->actingAs($this->user(), 'isp')->put(route('isp.bandwidth-invoices.update', $invoice), ['due_date' => '2026-11-20'])
            ->assertRedirect()->assertSessionHas('success');
        $this->assertDatabaseHas('radcheck', ['username' => $customer->username, 'attribute' => 'Cleartext-Password']);
        $this->put(route('isp.bandwidth-invoices.update', $invoice), ['due_date' => '2026-11-10'])->assertRedirect();
        $this->assertDatabaseHas('radcheck', ['username' => $customer->username, 'value' => 'Reject']);
        $this->post(route('isp.bandwidth-invoices.paid', $invoice))->assertRedirect();
        $this->put(route('isp.bandwidth-invoices.update', $invoice), ['due_date' => '2026-11-20'])->assertStatus(422);
    }

    public function test_payment_restores_a_customer_blocked_before_scheduler_ran(): void
    {
        $branch = $this->branch();
        $customer = $this->customer($branch);
        $billing = app(BandwidthBillingService::class);
        $billing->generate($branch);
        $billing->reconcile($branch);
        $this->assertEquals(0, $customer->fresh()->bandwidth_access_blocked);
        $this->travelTo(now()->setDate(2026, 11, 11));
        app(RadiusService::class)->syncCustomer($customer, false);
        $this->assertDatabaseHas('radcheck', ['username' => $customer->username, 'value' => 'Reject']);
        $this->actingAs($this->user(), 'isp')->post(route('isp.bandwidth-invoices.paid', BandwidthInvoice::firstOrFail()))->assertRedirect();
        $this->assertDatabaseHas('radcheck', ['username' => $customer->username, 'attribute' => 'Cleartext-Password']);
    }

    public function test_unpaid_invoice_prevents_type_change_and_invalid_bandwidth_settings_are_rejected(): void
    {
        $branch = $this->branch();
        app(BandwidthBillingService::class)->generate($branch);
        $this->actingAs($this->user(), 'isp')->put(route('isp.branches.update', $branch), [
            'name' => $branch->name, 'billing_type' => 'standard', 'is_active' => 1,
        ])->assertSessionHasErrors(['billing_type']);
        $this->assertTrue($branch->fresh()->isBandwidthOnly());
        $this->post(route('isp.branches.store'), [
            'name' => 'Invalid', 'billing_type' => 'bandwidth_only', 'bandwidth_mbps' => -1,
            'bandwidth_rate' => 70, 'bandwidth_gst' => 101, 'bandwidth_due_day' => 32,
        ])->assertSessionHasErrors(['bandwidth_mbps', 'bandwidth_gst', 'bandwidth_due_day']);
        $this->assertSame(1, Branch::count());
    }

    public function test_bandwidth_role_requires_a_branch_and_billing_fields_despite_a_forged_type(): void
    {
        $this->actingAs($this->user(), 'isp')->post(route('isp.users.store'), [
            'name' => 'Invalid operator', 'email' => 'invalid@example.test',
            'password' => 'password123', 'password_confirmation' => 'password123',
            'role' => 'bandwidth_only', 'billing_type' => 'standard', 'is_active' => 1,
        ])->assertSessionHasErrors(['phone', 'branch_id', 'bandwidth_mbps', 'bandwidth_rate', 'bandwidth_gst', 'bandwidth_due_day']);
        $this->assertFalse(User::where('email', 'invalid@example.test')->exists());
    }

    private function configureWhatsApp(): void
    {
        config(['app.whatsapp_phone_id' => 'test-phone-id', 'app.whatsapp_token' => 'test-token', 'app.whatsapp_invoice_button_parameter' => 'path']);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
    }

    public function test_whatsapp_uses_wifi_document_flow_with_bandwidth_links_and_sends_once_per_phone(): void
    {
        $this->configureWhatsApp();
        \Illuminate\Support\Facades\Http::fake(['https://graph.facebook.com/*' => \Illuminate\Support\Facades\Http::response(['messages' => [['id' => 'wamid.test-1']]], 200)]);
        $branch = $this->branch();
        $operator = $this->user($branch);
        $operator->update(['phone' => '9876543210']);
        $duplicate = $this->user($branch);
        $duplicate->update(['phone' => '+91 9876543210']);
        $inactive = $this->user($branch);
        $inactive->update(['phone' => '9999999999', 'is_active' => false]);
        $admin = $this->user();
        $admin->update(['phone' => '8888888888', 'branch_id' => $branch->id]);
        $billing = app(BandwidthBillingService::class);
        $billing->generate($branch);
        $service = app(\App\Isp\Services\BandwidthInvoiceWhatsAppService::class);
        $invoice = BandwidthInvoice::firstOrFail();
        $this->assertSame(0, $service->sendPending($branch));
        $this->assertSame(0, $service->sendPending($branch));
        \Illuminate\Support\Facades\Http::assertSentCount(1);
        \Illuminate\Support\Facades\Http::assertSent(function ($request) use ($invoice): bool {
            $components = collect($request['template']['components']);
            $body = $components->firstWhere('type', 'body');
            $header = $components->firstWhere('type', 'header');
            $button = $components->firstWhere('type', 'button');
            $this->assertSame('99120.00', $body['parameters'][3]['text']);
            $this->assertSame($invoice->number(), $body['parameters'][1]['text']);
            $this->assertSame('Oct 01, 2026 - Oct 31, 2026', $body['parameters'][2]['text']);
            $this->assertSame('Nov 10, 2026', $body['parameters'][4]['text']);
            $this->assertStringContainsString('/invoices/bandwidth/'.$invoice->id.'/pdf?signature=', $header['parameters'][0]['document']['link']);
            $this->assertStringStartsWith('invoices/bandwidth/'.$invoice->id.'?signature=', $button['parameters'][0]['text']);

            return $request['to'] === '919876543210' && $request['template']['name'] === 'zostream_wifi_invoice_v3';
        });
        $this->assertSame(1, $invoice->deliveries()->count());
        $delivery = $invoice->deliveries()->firstOrFail();
        $this->assertNotNull($delivery->sent_at);
        $this->assertSame('wamid.test-1', $delivery->provider_message_id);
        $this->assertSame(1, $delivery->attempts);
    }

    public function test_whatsapp_failure_waits_for_retry_then_recovers_without_duplicate_invoices(): void
    {
        $this->configureWhatsApp();
        \Illuminate\Support\Facades\Http::fake(['https://graph.facebook.com/*' => \Illuminate\Support\Facades\Http::sequence()
            ->push(['error' => ['message' => 'Provider temporarily unavailable']], 503)
            ->push(['messages' => [['id' => 'wamid.retry']]], 200)]);
        $branch = $this->branch();
        $operator = $this->user($branch);
        $operator->update(['phone' => '9876543210']);
        $this->artisan('isp:bandwidth-billing')->assertFailed();
        $invoice = BandwidthInvoice::firstOrFail();
        $delivery = $invoice->deliveries()->firstOrFail();
        $this->assertNull($delivery->sent_at);
        $this->assertNull($delivery->processing_at);
        $this->assertNotNull($delivery->last_error);
        $this->assertSame(1, $delivery->attempts);
        $this->artisan('isp:bandwidth-billing')->assertSuccessful();
        \Illuminate\Support\Facades\Http::assertSentCount(1);
        $this->travel(16)->minutes();
        $this->artisan('isp:bandwidth-billing')->assertSuccessful();
        \Illuminate\Support\Facades\Http::assertSentCount(2);
        $this->assertNotNull($delivery->fresh()->sent_at);
        $this->assertSame(2, $delivery->fresh()->attempts);
        $this->assertSame(1, BandwidthInvoice::count());
    }

    public function test_in_progress_delivery_is_not_duplicated_and_stale_claim_can_retry(): void
    {
        $this->configureWhatsApp();
        \Illuminate\Support\Facades\Http::fake(['https://graph.facebook.com/*' => \Illuminate\Support\Facades\Http::response(['messages' => [['id' => 'wamid.stale']]], 200)]);
        $branch = $this->branch();
        $operator = $this->user($branch);
        $operator->update(['phone' => '9876543210']);
        app(BandwidthBillingService::class)->generate($branch);
        $invoice = BandwidthInvoice::firstOrFail();
        $invoice->deliveries()->create(['phone' => '919876543210', 'recipient_name' => $operator->name, 'processing_at' => now()]);
        $service = app(\App\Isp\Services\BandwidthInvoiceWhatsAppService::class);
        $service->sendInvoice($invoice);
        \Illuminate\Support\Facades\Http::assertNothingSent();
        $this->travel(16)->minutes();
        $service->sendInvoice($invoice);
        \Illuminate\Support\Facades\Http::assertSentCount(1);
    }

    public function test_public_bandwidth_invoice_and_pdf_require_signatures_and_have_separate_ui(): void
    {
        $branch = $this->branch();
        app(BandwidthBillingService::class)->generate($branch);
        $invoice = BandwidthInvoice::firstOrFail();
        $links = app(\App\Isp\Services\BandwidthInvoiceWhatsAppService::class);
        $this->get(route('invoice.bandwidth.show', $invoice))->assertForbidden();
        $this->get(route('invoice.bandwidth.pdf', $invoice))->assertForbidden();
        $this->get($links->viewUrl($invoice))->assertOk()->assertViewIs('invoices.bandwidth_show')
            ->assertSee('Business Bandwidth')->assertSee('99,120.00')->assertSee('GST')->assertSee('Please settle this invoice by')
            ->assertDontSee('Mark as Paid')->assertSee('Zo Stream WIFI')->assertDontSee('ZoStream');
        $this->get($links->viewUrl($invoice).'&extra=tampered')->assertForbidden();
        $this->view('invoices.bandwidth_pdf', ['invoice' => $invoice])->assertSee('Please settle by');
        $pdf = $this->get($links->pdfUrl($invoice))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertGreaterThan(5000, strlen($pdf->getContent()));
        $invoice->update(['paid_at' => now()]);
        $this->get($links->viewUrl($invoice))->assertOk()->assertSee('Payment recorded');
    }

    public function test_manual_whatsapp_attempt_is_admin_only_and_standard_branches_do_not_send(): void
    {
        $this->configureWhatsApp();
        \Illuminate\Support\Facades\Http::fake(['https://graph.facebook.com/*' => \Illuminate\Support\Facades\Http::response(['messages' => [['id' => 'wamid.manual']]], 200)]);
        $branch = $this->branch();
        $operator = $this->user($branch);
        $operator->update(['phone' => '9876543210']);
        app(BandwidthBillingService::class)->generate($branch);
        $invoice = BandwidthInvoice::firstOrFail();
        $this->actingAs($operator, 'isp')->post(route('isp.bandwidth-invoices.whatsapp', $invoice))->assertForbidden();
        $this->actingAs($this->user(), 'isp')->post(route('isp.bandwidth-invoices.whatsapp', $invoice))->assertRedirect()->assertSessionHas('success');
        $this->post(route('isp.bandwidth-invoices.whatsapp', $invoice))->assertRedirect();
        \Illuminate\Support\Facades\Http::assertSentCount(1);
        $branch->update(['billing_type' => 'standard']);
        $this->assertSame(0, app(\App\Isp\Services\BandwidthInvoiceWhatsAppService::class)->sendPending($branch));
        \Illuminate\Support\Facades\Http::assertSentCount(1);
    }

    public function test_whatsapp_failure_does_not_prevent_other_branches_being_blocked(): void
    {
        $this->configureWhatsApp();
        \Illuminate\Support\Facades\Http::fake(['https://graph.facebook.com/*' => \Illuminate\Support\Facades\Http::response(['error' => ['message' => 'Unavailable']], 503)]);
        $first = $this->branch();
        $operator = $this->user($first);
        $operator->update(['phone' => '9876543210']);
        $firstCustomer = $this->customer($first);
        $second = $this->branch(['name' => 'Second bandwidth branch']);
        $secondCustomer = $this->customer($second);
        $this->travelTo(now()->setDate(2026, 11, 11));
        $this->artisan('isp:bandwidth-billing')->assertFailed();
        foreach ([$firstCustomer, $secondCustomer] as $customer) {
            $this->assertDatabaseHas('radcheck', ['username' => $customer->username, 'attribute' => 'Auth-Type', 'value' => 'Reject']);
        }
        $this->assertSame(2, BandwidthInvoice::count());
    }

    public function test_phone_is_optional_for_standard_roles_and_invalid_phone_is_rejected(): void
    {
        $this->actingAs($this->user(), 'isp');
        $data = ['name' => 'New admin', 'email' => 'new-admin@example.test', 'password' => 'password123', 'password_confirmation' => 'password123', 'role' => 'admin', 'is_active' => 1];
        $this->postJson(route('isp.users.store'), $data + ['phone' => ['invalid']])->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->post(route('isp.users.store'), $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull(User::where('email', 'new-admin@example.test')->firstOrFail()->phone);
    }

    private function partnerSetup(): array
    {
        $parent = $this->branch(['name' => 'Parent A']);
        $branch = Branch::create(['name' => 'Sub B', 'billing_type' => 'sub_branch',
            'parent_branch_id' => $parent->id, 'parent_share_percentage' => 60, 'is_active' => true]);
        $package = Package::withoutEvents(fn () => Package::create(['name' => 'Monthly 1000', 'price' => 1000, 'is_active' => true]));
        $customer = $this->customer($branch, ['package_id' => $package->id, 'expires_at' => '2026-11-30']);
        app(\App\Isp\Services\PartnerSharingService::class)->recordInitial($customer);

        return [$parent, $branch, $package, $customer];
    }

    public function test_partner_activation_and_renewal_snapshot_sharing_without_payments_and_deduplicate_retries(): void
    {
        [$parent, $branch, $package, $customer] = $this->partnerSetup();
        $period = \App\Isp\Models\ServicePeriod::firstOrFail();
        $this->assertSame('1000.00', $period->service_value);
        $this->assertSame('600.00', $period->parent_share);
        $this->assertSame('400.00', $period->branch_share);
        $this->assertSame('2026-11-01', $period->starts_on->toDateString());
        $this->assertSame('2026-11-30', $period->ends_on->toDateString());
        app(\App\Isp\Services\PartnerSharingService::class)->recordInitial($customer);
        $customer->update(['status' => 'suspended']);
        $customer->update(['status' => 'active']);
        $this->assertDatabaseCount('isp_service_periods', 1);
        $branch->update(['parent_share_percentage' => 50]);
        $package->updateQuietly(['price' => 2000]);
        $operator = $this->user($branch);
        $this->actingAs($operator, 'isp');
        $data = ['package_id' => $package->id, 'request_key' => (string) \Illuminate\Support\Str::uuid()];
        $this->post(route('isp.partners.renew', $customer), $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('isp.partners.renew', $customer), $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('isp_service_periods', 2);
        $renewal = \App\Isp\Models\ServicePeriod::latest('id')->firstOrFail();
        $this->assertSame('1000.00', $renewal->parent_share);
        $this->assertSame('2026-11-01', $renewal->starts_on->toDateString());
        $this->assertSame('2026-12-01', $customer->fresh()->expires_at->toDateString());
        $this->assertSame('600.00', $period->fresh()->parent_share);
        $this->assertDatabaseCount('bandwidth_invoices', 0);
    }

    public function test_partner_expired_renewal_starts_today_and_activates_service(): void
    {
        [, $branch, $package, $customer] = $this->partnerSetup();
        $customer->update(['status' => 'suspended']);
        $this->travelTo(now()->setDate(2027, 1, 10));
        $this->actingAs($this->user($branch), 'isp')->post(route('isp.partners.renew', $customer), [
            'package_id' => $package->id, 'request_key' => (string) \Illuminate\Support\Str::uuid(),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('2027-02-09', $customer->fresh()->expires_at->toDateString());
        $this->assertSame('active', $customer->fresh()->status);
        $this->assertDatabaseHas('radcheck', ['username' => $customer->username, 'attribute' => 'Cleartext-Password']);
    }

    public function test_parent_invoice_blocks_and_payment_restores_only_eligible_sub_branch_customers(): void
    {
        [$parent, $branch, , $customer] = $this->partnerSetup();
        $suspended = $this->customer($branch, ['status' => 'suspended']);
        $expired = $this->customer($branch, ['expires_at' => '2026-10-31']);
        $this->travelTo(now()->setDate(2026, 11, 11));
        $billing = app(BandwidthBillingService::class);
        $billing->generate($parent);
        $this->assertSame(0, $billing->generate($branch));
        $this->assertSame(0, $billing->reconcile($parent));
        $this->assertTrue($customer->fresh()->bandwidthBlocked());
        $this->assertDatabaseHas('radcheck', ['username' => $customer->username, 'attribute' => 'Auth-Type', 'value' => 'Reject']);
        $this->actingAs($this->user(), 'isp')->post(route('isp.bandwidth-invoices.paid', BandwidthInvoice::firstOrFail()))->assertRedirect();
        $this->assertFalse($customer->fresh()->bandwidthBlocked());
        $this->assertDatabaseHas('radcheck', ['username' => $customer->username, 'attribute' => 'Cleartext-Password']);
        foreach ([$suspended, $expired] as $blocked) {
            $this->assertDatabaseHas('radcheck', ['username' => $blocked->username, 'attribute' => 'Auth-Type', 'value' => 'Reject']);
        }
    }

    public function test_parent_controls_own_child_only_and_cannot_bypass_overdue_invoice(): void
    {
        [$parent, $branch, , $customer] = $this->partnerSetup();
        $operator = $this->user($parent);
        $this->actingAs($operator, 'isp');
        $this->post(route('isp.partners.branch-access', $branch), ['access_suspended' => 1, 'reason' => 'Maintenance'])->assertRedirect();
        $this->assertTrue($customer->fresh()->bandwidthBlocked());
        $this->post(route('isp.partners.customer-access', $customer), ['status' => 'active', 'reason' => 'Restore customer'])->assertRedirect();
        $this->assertDatabaseHas('radcheck', ['username' => $customer->username, 'attribute' => 'Auth-Type', 'value' => 'Reject']);
        $this->travelTo(now()->setDate(2026, 11, 11));
        app(BandwidthBillingService::class)->generate($parent);
        $this->post(route('isp.partners.branch-access', $branch), ['access_suspended' => 0, 'reason' => 'Maintenance complete'])->assertRedirect();
        $this->assertTrue($customer->fresh()->bandwidthBlocked());
        $this->assertDatabaseHas('radcheck', ['username' => $customer->username, 'attribute' => 'Auth-Type', 'value' => 'Reject']);
        $other = $this->branch(['name' => 'Other parent']);
        $this->actingAs($this->user($other), 'isp');
        $this->get(route('isp.partners.index', ['branch_id' => $branch->id]))->assertForbidden();
        $this->post(route('isp.partners.branch-access', $branch), ['access_suspended' => 0, 'reason' => 'Wrong parent'])->assertForbidden();
        $this->post(route('isp.partners.customer-access', $customer), ['status' => 'active', 'reason' => 'Wrong parent'])->assertForbidden();
        $this->actingAs($this->user($branch), 'isp');
        $this->post(route('isp.partners.branch-access', $branch), ['access_suspended' => 0, 'reason' => 'Self restore'])->assertForbidden();
    }

    public function test_partner_settlements_require_parent_confirmation_allocate_oldest_and_prevent_overpayment(): void
    {
        [$parent, $branch, , $customer] = $this->partnerSetup();
        $this->actingAs($this->user($branch), 'isp');
        $data = ['amount' => 400, 'reference' => 'BANK-123'];
        $this->post(route('isp.partners.settlements.submit', $branch), $data)->assertRedirect();
        $this->post(route('isp.partners.settlements.submit', $branch), $data)->assertRedirect();
        $this->assertDatabaseCount('isp_partner_settlements', 1);
        $settlement = \App\Isp\Models\PartnerSettlement::firstOrFail();
        $this->get(route('isp.partners.index'))->assertOk()->assertViewHas('totals', fn ($totals) => $totals['balance'] === 600.0 && $totals['pending'] === 400.0);
        $this->assertFalse($customer->fresh()->bandwidthBlocked());
        $this->postJson(route('isp.partners.settlements.submit', $branch), ['amount' => 201, 'reference' => 'TOO-MUCH'])->assertUnprocessable();
        $this->post(route('isp.partners.settlements.review', $settlement), ['status' => 'confirmed'])->assertForbidden();
        $this->actingAs($this->user($parent), 'isp');
        $this->post(route('isp.partners.settlements.review', $settlement), ['status' => 'confirmed'])->assertRedirect();
        $this->post(route('isp.partners.settlements.review', $settlement), ['status' => 'confirmed'])->assertRedirect();
        $this->assertDatabaseCount('isp_partner_settlement_allocations', 1);
        $this->assertDatabaseHas('isp_partner_settlement_allocations', ['settlement_id' => $settlement->id, 'amount' => 400]);
        $this->get(route('isp.partners.index'))->assertOk()->assertViewHas('totals', fn ($totals) => $totals['balance'] === 200.0 && $totals['pending'] === 0.0);
        $this->postJson(route('isp.partners.settlements.review', $settlement), ['status' => 'rejected', 'review_note' => 'Already reviewed'])->assertUnprocessable();
        $this->assertSame('confirmed', $settlement->fresh()->status);
    }

    public function test_rejected_settlement_keeps_balance_and_releases_pending_amount(): void
    {
        [$parent, $branch] = $this->partnerSetup();
        $this->actingAs($this->user($branch), 'isp')->post(route('isp.partners.settlements.submit', $branch), ['amount' => 600, 'reference' => 'CASH-1'])->assertRedirect();
        $settlement = \App\Isp\Models\PartnerSettlement::firstOrFail();
        $this->actingAs($this->user($parent), 'isp');
        $this->postJson(route('isp.partners.settlements.review', $settlement), ['status' => 'rejected'])->assertUnprocessable()->assertJsonValidationErrors('review_note');
        $this->post(route('isp.partners.settlements.review', $settlement), ['status' => 'rejected', 'review_note' => 'Money not received'])->assertRedirect();
        $this->assertDatabaseCount('isp_partner_settlement_allocations', 0);
        $this->get(route('isp.partners.index'))->assertOk()->assertViewHas('totals', fn ($totals) => $totals['balance'] === 600.0 && $totals['pending'] === 0.0);
    }

    public function test_sub_branch_has_no_customer_checkout_and_parent_cannot_renew_or_submit_as_child(): void
    {
        [$parent, $branch, $package, $customer] = $this->partnerSetup();
        $this->actingAs($this->user($branch), 'isp');
        $this->get(route('isp.payments.index'))->assertRedirect(route('isp.partners.index'));
        $this->postJson(route('isp.payments.checkout'), ['customer_id' => $customer->id])->assertForbidden();
        $this->postJson(route('isp.payments.store'), ['customer_id' => $customer->id, 'method' => 'cash'])->assertForbidden();
        $this->delete(route('isp.customers.destroy', $customer))->assertForbidden();
        $this->actingAs($this->user($parent), 'isp');
        $this->post(route('isp.partners.renew', $customer), ['package_id' => $package->id, 'request_key' => (string) \Illuminate\Support\Str::uuid()])->assertForbidden();
        $this->post(route('isp.partners.settlements.submit', $branch), ['amount' => 100, 'reference' => 'WRONG-ACTOR'])->assertForbidden();
    }

    public function test_partner_customer_edits_and_import_style_updates_cannot_extend_unbilled_service(): void
    {
        [, , , $customer] = $this->partnerSetup();
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $customer->update(['expires_at' => '2030-01-01']);
    }

    public function test_admin_can_configure_sub_branch_but_cannot_create_cycle_or_reparent_history(): void
    {
        [$parent, $branch] = $this->partnerSetup();
        $this->actingAs($this->user(), 'isp');
        $this->get(route('isp.branches.index'))->assertOk()->assertSee('Sub-branch — partner sharing');
        $data = ['name' => 'New sub-branch', 'billing_type' => 'sub_branch', 'parent_branch_id' => $parent->id,
            'parent_share_percentage' => 60, 'operator_percentage' => 99, 'ott_deduction' => 50, 'is_active' => 1];
        $this->post(route('isp.branches.store'), $data)->assertRedirect()->assertSessionHasNoErrors();
        $new = Branch::where('name', 'New sub-branch')->firstOrFail();
        $this->assertNull($new->operator_percentage);
        $this->assertNull($new->ott_deduction);
        $this->postJson(route('isp.branches.store'), array_replace($data, ['name' => 'Invalid', 'parent_branch_id' => $branch->id]))->assertUnprocessable()->assertJsonValidationErrors('parent_branch_id');
        $this->putJson(route('isp.branches.update', $parent), array_replace($data, ['name' => $parent->name, 'parent_branch_id' => $parent->id]))->assertUnprocessable();
        $other = $this->branch(['name' => 'Another parent']);
        $this->putJson(route('isp.branches.update', $branch), array_replace($data, ['name' => $branch->name, 'parent_branch_id' => $other->id]))->assertUnprocessable()->assertJsonValidationErrors('parent_branch_id');
        $this->delete(route('isp.branches.destroy', $branch))->assertRedirect()->assertSessionHas('error');
        $this->assertDatabaseHas('branches', ['id' => $branch->id]);
    }

    public function test_creating_sub_branch_login_preserves_branch_billing_and_shares(): void
    {
        [, $branch] = $this->partnerSetup();
        $this->actingAs($this->user(), 'isp')->post(route('isp.users.store'), [
            'name' => 'B operator', 'email' => 'b-operator@example.test', 'password' => 'password123',
            'password_confirmation' => 'password123', 'role' => 'branch_operator', 'branch_id' => $branch->id, 'is_active' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($branch->fresh()->isSubBranch());
        $this->assertSame('60.00', $branch->fresh()->parent_share_percentage);
    }

    public function test_sub_branch_onboarding_without_model_events_still_records_initial_sharing(): void
    {
        [, $branch, $package] = $this->partnerSetup();
        Schema::create('customer_router_payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('customer_id');
            $table->unsignedBigInteger('operator_id')->nullable();
            $table->string('router_condition');
            $table->decimal('amount', 12, 2);
            $table->string('status');
            $table->text('notes')->nullable();
            $table->timestamps();
        });
        $radius = Mockery::mock(RadiusService::class);
        $radius->shouldReceive('syncCustomer')->once()->andReturn(['active' => true]);
        $subscriptions = Mockery::mock(\App\Isp\Services\ZoStreamSubscriptionService::class);
        $subscriptions->shouldReceive('activateComplimentaryAccess')->once()->andReturn([]);
        $service = new \App\Isp\Services\CustomerOnboardingService(Mockery::mock(\App\Http\Controllers\CashFreeController::class), $radius, $subscriptions);
        $operator = $this->user($branch);
        $result = $service->createWithoutPayment(['branch_id' => $branch->id, 'package_id' => $package->id,
            'name' => 'New B customer', 'username' => 'new-b-customer', 'password' => 'secret', 'status' => 'active'], 'old', 0, null, $operator->id);
        $this->assertNull($result['sync_error']);
        $this->assertSame('2026-12-01', $result['customer']->expires_at->toDateString());
        $this->assertDatabaseHas('isp_service_periods', ['customer_id' => $result['customer']->id,
            'created_by' => $operator->id, 'service_value' => 1000, 'parent_share' => 600, 'branch_share' => 400]);
        $this->assertDatabaseCount('isp_service_periods', 2);
    }

    public function test_scheduled_bandwidth_billing_enforces_parent_invoice_for_sub_branch(): void
    {
        [$parent, , , $customer] = $this->partnerSetup();
        $this->travelTo(now()->setDate(2026, 11, 11));
        $this->artisan('isp:bandwidth-billing')->assertSuccessful();
        $this->assertDatabaseCount('bandwidth_invoices', 1);
        $this->assertDatabaseHas('bandwidth_invoices', ['branch_id' => $parent->id]);
        $this->assertDatabaseHas('customers', ['id' => $customer->id, 'bandwidth_access_blocked' => true]);
        $this->assertDatabaseHas('radcheck', ['username' => $customer->username, 'attribute' => 'Auth-Type', 'value' => 'Reject']);
    }

    public function test_partner_renewal_rejects_disallowed_package_and_cross_customer_retry_key(): void
    {
        [, $branch, $package, $customer] = $this->partnerSetup();
        $otherPackage = Package::withoutEvents(fn () => Package::create(['name' => 'Other', 'price' => 2000, 'is_active' => true]));
        $branch->packages()->sync([$package->id]);
        $this->actingAs($this->user($branch), 'isp');
        $this->postJson(route('isp.partners.renew', $customer), ['package_id' => $otherPackage->id,
            'request_key' => (string) \Illuminate\Support\Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('package_id');
        $data = ['package_id' => $package->id, 'request_key' => (string) \Illuminate\Support\Str::uuid()];
        $this->post(route('isp.partners.renew', $customer), $data)->assertRedirect();
        $other = $this->customer($branch, ['package_id' => $package->id]);
        $this->postJson(route('isp.partners.renew', $other), $data)->assertUnprocessable();
        $this->assertDatabaseCount('isp_service_periods', 2);
    }

    public function test_deleted_customer_and_panel_user_retain_sharing_and_audit_snapshots(): void
    {
        [, $branch, , $customer] = $this->partnerSetup();
        $operator = $this->user($branch);
        $this->actingAs($operator, 'isp');
        $customer->update(['status' => 'suspended']);
        $name = $operator->name;
        $operator->delete();
        auth('isp')->logout();
        $customer->delete();
        $this->assertDatabaseCount('isp_service_periods', 1);
        $this->assertDatabaseHas('isp_service_periods', ['customer_id' => null, 'username' => $customer->username, 'parent_share' => 600]);
        $this->assertDatabaseHas('isp_partner_audits', ['action' => 'customer_service_updated', 'actor_id' => null, 'actor_name' => $name]);
    }

    public function test_paid_parent_invoice_keeps_child_branch_suspension_in_force(): void
    {
        [$parent, $branch, , $customer] = $this->partnerSetup();
        $branch->update(['access_suspended' => true]);
        $this->travelTo(now()->setDate(2026, 11, 11));
        app(BandwidthBillingService::class)->generate($parent);
        $this->actingAs($this->user(), 'isp')->post(route('isp.bandwidth-invoices.paid', BandwidthInvoice::firstOrFail()))->assertRedirect();
        $this->assertTrue($customer->fresh()->bandwidthBlocked());
        $this->assertDatabaseHas('radcheck', ['username' => $customer->username, 'attribute' => 'Auth-Type', 'value' => 'Reject']);
        $this->post(route('isp.partners.branch-access', $branch), ['access_suspended' => 0, 'reason' => 'Branch cleared'])->assertRedirect();
        $this->assertFalse($customer->fresh()->bandwidthBlocked());
        $this->assertDatabaseHas('radcheck', ['username' => $customer->username, 'attribute' => 'Cleartext-Password']);
    }

    public function test_sub_branch_customer_form_uses_service_renewal_instead_of_free_expiry_edits(): void
    {
        [, $branch, $package, $customer] = $this->partnerSetup();
        DB::table('routers')->insert(['id' => 1, 'name' => 'Shared router']);
        $customer->updateQuietly(['router_id' => 1]);
        $this->actingAs($this->user($branch), 'isp');
        $this->get(route('isp.customers.edit', $customer))->assertOk()
            ->assertSee('Use Partner sharing to renew service')
            ->assertSee('name="package_id" value="'.$package->id.'"', false)
            ->assertDontSee('name="expires_at"', false);
        $this->get(route('isp.partners.index', ['month' => '']))->assertOk()->assertViewHas('month', '2026-11');
    }

    public function test_failed_parent_customer_disconnect_is_retried_by_scheduled_billing(): void
    {
        [$parent, , , $customer] = $this->partnerSetup();
        DB::table('routers')->insert(['id' => 1, 'name' => 'Shared router']);
        $customer->updateQuietly(['router_id' => 1]);
        app(BandwidthBillingService::class)->reconcile($parent);
        $this->assertEquals(0, $customer->fresh()->bandwidth_access_blocked);
        $mikrotik = Mockery::mock(MikroTikService::class);
        $mikrotik->shouldReceive('disconnectPppUser')->once()->andThrow(new \RuntimeException('Router offline'));
        $mikrotik->shouldReceive('disconnectPppUsers')->once()->andReturn(1);
        $this->app->instance(MikroTikService::class, $mikrotik);
        $this->actingAs($this->user($parent), 'isp')->post(route('isp.partners.customer-access', $customer), [
            'status' => 'suspended', 'reason' => 'Service stopped',
        ])->assertRedirect()->assertSessionHas('warning');
        $this->assertSame('suspended', $customer->fresh()->status);
        $this->assertNull($customer->fresh()->bandwidth_access_blocked);
        $this->artisan('isp:bandwidth-billing')->assertSuccessful();
        $this->assertEquals(0, $customer->fresh()->bandwidth_access_blocked);
        $this->assertDatabaseHas('radcheck', ['username' => $customer->username, 'attribute' => 'Auth-Type', 'value' => 'Reject']);
    }

    public function test_partner_migration_resumes_mysql_partial_schema_without_losing_data(): void
    {
        [$parent, $branch] = $this->partnerSetup();
        $period = \App\Isp\Models\ServicePeriod::firstOrFail();
        $settlement = \App\Isp\Models\PartnerSettlement::create(['parent_branch_id' => $parent->id,
            'branch_id' => $branch->id, 'amount' => 100, 'reference' => 'PRESERVED', 'status' => 'confirmed']);

        foreach ([false, true] as $existingForeignKeys) {
            // Depending on DDL statement order, MySQL may already have added
            // the foreign keys before the overlong unique index failed.
            Schema::drop('isp_partner_settlement_allocations');
            Schema::create('isp_partner_settlement_allocations', function (Blueprint $table) use ($existingForeignKeys): void {
                $table->id();
                if ($existingForeignKeys) {
                    $table->foreignId('settlement_id')->constrained('isp_partner_settlements')->restrictOnDelete();
                    $table->foreignId('service_period_id')->constrained('isp_service_periods')->restrictOnDelete();
                } else {
                    $table->unsignedBigInteger('settlement_id');
                    $table->unsignedBigInteger('service_period_id');
                }
                $table->decimal('amount', 12, 2);
            });
            DB::table('isp_partner_settlement_allocations')->insert(['settlement_id' => $settlement->id,
                'service_period_id' => $period->id, 'amount' => 100]);
            $migration = require database_path('migrations/2026_12_29_000001_add_isp_partner_sharing.php');
            $migration->up();
            $migration->up();

            $this->assertTrue(Schema::hasIndex('isp_partner_settlement_allocations', ['settlement_id', 'service_period_id'], 'unique'));
            $this->assertCount(2, Schema::getForeignKeys('isp_partner_settlement_allocations'));
            $this->assertDatabaseHas('isp_partner_settlement_allocations', ['settlement_id' => $settlement->id, 'amount' => 100]);
            $this->assertDatabaseHas('isp_service_periods', ['id' => $period->id, 'parent_share' => 600]);
            $this->assertDatabaseHas('isp_partner_settlements', ['id' => $settlement->id, 'reference' => 'PRESERVED']);
            $this->assertSame($parent->id, $branch->fresh()->parent_branch_id);
        }
    }

    public function test_partner_migration_mysql_ddl_uses_identifiers_within_mysql_limit(): void
    {
        $originalSchema = Schema::getFacadeRoot();
        $connection = new \Illuminate\Database\MySqlConnection(
            fn () => throw new \RuntimeException('DDL compilation must not connect to a database.'),
            'migration_test', '', ['version' => '8.0.36']
        );
        try {
            Schema::swap($connection->getSchemaBuilder());
            $queries = $connection->pretend(function (): void {
                (require database_path('migrations/2026_12_29_000001_add_isp_partner_sharing.php'))->up();
        (require database_path('migrations/2027_01_02_000001_allow_isp_renewals_with_same_expiry.php'))->up();
            });
        } finally {
            Schema::swap($originalSchema);
        }
        $this->assertStringContainsString('isp_partner_alloc_period_unique', implode("\n", array_column($queries, 'query')));
        foreach ($queries as $query) {
            preg_match_all('/`([^`]+)`/', $query['query'], $identifiers);
            foreach ($identifiers[1] as $identifier) {
                $this->assertLessThanOrEqual(64, strlen($identifier), 'Overlong MySQL identifier: '.$identifier);
            }
        }
    }

    private function prepareCustomerDirectoryTables(): void
    {
        Schema::create('customer_router_payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('customer_id');
            $table->string('status');
        });
        Schema::create('radacct', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('router_id')->nullable();
            $table->string('nasipaddress')->nullable();
            $table->string('username');
            $table->unsignedBigInteger('acctinputoctets')->default(0);
            $table->unsignedBigInteger('acctoutputoctets')->default(0);
            $table->timestamp('acctupdatetime')->nullable();
            $table->timestamp('acctstoptime')->nullable();
            $table->timestamp('acctstarttime')->nullable();
        });
    }

    public function test_customer_parent_filter_scopes_directory_export_and_bulk_sync_even_on_shared_router(): void
    {
        [$parent, $branch, , $childCustomer] = $this->partnerSetup();
        $this->prepareCustomerDirectoryTables();
        DB::table('routers')->insert(['id' => 1, 'name' => 'Shared router']);
        $childCustomer->updateQuietly(['router_id' => 1]);
        $parentCustomer = $this->customer($parent, ['router_id' => 1]);
        $otherParent = $this->branch(['name' => 'Unrelated parent']);
        $other = $this->customer($otherParent, ['router_id' => 1]);
        $mikrotik = Mockery::mock(MikroTikService::class);
        $mikrotik->shouldReceive('activePppUsers')->andReturn([]);
        $this->app->instance(MikroTikService::class, $mikrotik);
        $this->actingAs($this->user(), 'isp');
        $filters = ['parent_branch_id' => $parent->id, 'router_id' => 1, 'status' => 'active'];
        $expected = collect([$parentCustomer->id, $childCustomer->id])->sort()->values()->all();
        $this->get(route('isp.customers.index', $filters))->assertOk()
            ->assertSee('Parent bandwidth partner')
            ->assertViewHas('customers', fn ($customers) => $customers->pluck('id')->sort()->values()->all() === $expected);
        $this->get(route('isp.customers.index', $filters + ['branch_id' => $branch->id]))->assertOk()
            ->assertViewHas('customers', fn ($customers) => $customers->pluck('id')->all() === [$childCustomer->id]);
        $this->get(route('isp.customers.index', $filters + ['branch_id' => $otherParent->id]))->assertOk()
            ->assertViewHas('customers', fn ($customers) => $customers->isEmpty());
        $this->get(route('isp.customers.index', array_replace($filters, ['status' => 'offline'])))->assertOk()
            ->assertViewHas('customers', fn ($customers) => $customers->pluck('id')->sort()->values()->all() === $expected);
        $csv = $this->get(route('isp.customers.export', $filters))->assertOk()->streamedContent();
        $this->assertStringContainsString($parentCustomer->username, $csv);
        $this->assertStringContainsString($childCustomer->username, $csv);
        $this->assertStringNotContainsString($other->username, $csv);
        $this->postJson(route('isp.customers.sync-all'), $filters)->assertOk()->assertJson(['total' => 2, 'batch_synced' => 2]);
        $this->assertDatabaseMissing('radcheck', ['username' => $other->username]);
    }

    public function test_operator_cannot_broaden_customer_access_with_forged_parent_filter(): void
    {
        [, $branch, , $customer] = $this->partnerSetup();
        $this->prepareCustomerDirectoryTables();
        $otherParent = $this->branch(['name' => 'Unrelated partner']);
        $other = $this->customer($otherParent);
        $this->actingAs($this->user($branch), 'isp');
        $filters = ['parent_branch_id' => $otherParent->id, 'branch_id' => $otherParent->id, 'status' => 'active'];
        $this->get(route('isp.customers.index', $filters))->assertOk()
            ->assertDontSee('id="customerParentFilter"', false)
            ->assertViewHas('customers', fn ($customers) => $customers->pluck('id')->all() === [$customer->id]);
        $csv = $this->get(route('isp.customers.export', $filters))->assertOk()->streamedContent();
        $this->assertStringContainsString($customer->username, $csv);
        $this->assertStringNotContainsString($other->username, $csv);
    }

    public function test_partner_workspace_views_keep_role_specific_actions_and_search_context(): void
    {
        [$parent, $branch, , $customer] = $this->partnerSetup();
        $this->actingAs($this->user(), 'isp');
        foreach (['overview', 'customers', 'periods', 'settlements', 'activity'] as $view) {
            $this->get(route('isp.partners.index', ['branch_id' => $branch->id, 'view' => $view]))->assertOk()
                ->assertViewHas('activeView', $view)->assertSee('aria-current="page"', false);
        }
        $this->getJson(route('isp.partners.index', ['view' => '../auth/login']))->assertUnprocessable()->assertJsonValidationErrors('view');
        $this->actingAs($this->user($branch), 'isp');
        $this->get(route('isp.partners.index', ['search' => $customer->username]))->assertOk()
            ->assertViewHas('activeView', 'customers')->assertSee($customer->username)
            ->assertSee(route('isp.partners.renew', $customer), false)
            ->assertDontSee(route('isp.partners.customer-access', $customer), false)
            ->assertDontSee(route('isp.partners.branch-access', $branch), false);
        $this->actingAs($this->user($parent), 'isp');
        $this->get(route('isp.partners.index', ['view' => 'customers']))->assertOk()
            ->assertDontSee(route('isp.partners.renew', $customer), false)
            ->assertSee(route('isp.partners.customer-access', $customer), false)
            ->assertSee(route('isp.partners.branch-access', $branch), false);
    }

    public function test_partner_settlement_status_filter_does_not_change_lifetime_balance(): void
    {
        [$parent, $branch] = $this->partnerSetup();
        \App\Isp\Models\PartnerSettlement::create(['parent_branch_id' => $parent->id, 'branch_id' => $branch->id,
            'amount' => 100, 'reference' => 'PENDING-RECEIPT', 'status' => 'pending']);
        \App\Isp\Models\PartnerSettlement::create(['parent_branch_id' => $parent->id, 'branch_id' => $branch->id,
            'amount' => 50, 'reference' => 'CONFIRMED-RECEIPT', 'status' => 'confirmed']);
        $this->actingAs($this->user($branch), 'isp');
        $this->get(route('isp.partners.index', ['view' => 'settlements', 'settlement_status' => 'pending', 'month' => '2027-01']))->assertOk()
            ->assertSee('PENDING-RECEIPT')->assertDontSee('CONFIRMED-RECEIPT')
            ->assertViewHas('settlements', fn ($settlements) => $settlements->total() === 1)
            ->assertViewHas('totals', fn ($totals) => $totals['balance'] === 550.0 && $totals['pending'] === 100.0);
    }

    public function test_sub_branch_expiry_blocks_at_next_midnight_and_renewal_restores_access(): void
    {
        [, $branch, $package, $customer] = $this->partnerSetup();
        Schema::table('customers', fn (Blueprint $table) => $table->date('expiry_suspended_for')->nullable());
        DB::table('routers')->insert(['id' => 1, 'name' => 'Expiry test router']);
        $customer->updateQuietly(['router_id' => 1]);
        $mikrotik = Mockery::mock(MikroTikService::class);
        $mikrotik->shouldReceive('disconnectPppUser')->once()
            ->with(Mockery::type(\App\Isp\Models\Router::class), $customer->username)->andReturn(1);
        $this->app->instance(MikroTikService::class, $mikrotik);
        $this->travelTo(now()->setDate(2026, 11, 30)->endOfDay()->setMicrosecond(0));

        $this->assertTrue(app(RadiusService::class)->syncCustomer($customer->fresh())['active']);
        $this->assertDatabaseHas('radcheck', ['username' => $customer->username,
            'attribute' => 'Expiration', 'value' => '01 Dec 2026 00:00:00']);
        $this->artisan('isp:suspend-expired')
            ->expectsOutput('ISP expiry processing complete: 0 processed, 0 failed, 0 skipped.')->assertSuccessful();

        $this->travelTo(now()->addSecond());
        $this->artisan('isp:suspend-expired')
            ->expectsOutput("Processed expired customer #{$customer->id}; disconnected 1 session(s).")
            ->assertSuccessful();
        $this->assertDatabaseHas('radcheck', ['username' => $customer->username, 'attribute' => 'Auth-Type', 'value' => 'Reject']);
        $this->assertDatabaseMissing('radcheck', ['username' => $customer->username, 'attribute' => 'Cleartext-Password']);
        $this->assertSame('active', $customer->fresh()->status);
        $this->assertSame('2026-11-30', $customer->fresh()->expiry_suspended_for->toDateString());
        $this->artisan('isp:suspend-expired')
            ->expectsOutputToContain('ISP expiry processing complete: 0 processed, 0 failed,')->assertSuccessful();

        $this->actingAs($this->user($branch), 'isp')->post(route('isp.partners.renew', $customer), [
            'package_id' => $package->id, 'request_key' => (string) \Illuminate\Support\Str::uuid(),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('2026-12-31', $customer->fresh()->expires_at->toDateString());
        $this->assertDatabaseHas('radcheck', ['username' => $customer->username, 'attribute' => 'Cleartext-Password']);
        $this->assertDatabaseMissing('radcheck', ['username' => $customer->username, 'attribute' => 'Auth-Type', 'value' => 'Reject']);
        $this->assertDatabaseCount('isp_service_periods', 2);
    }

    public function test_expired_sub_branch_login_is_rejected_even_when_session_disconnect_fails_and_retries(): void
    {
        [, , , $customer] = $this->partnerSetup();
        Schema::table('customers', fn (Blueprint $table) => $table->date('expiry_suspended_for')->nullable());
        DB::table('routers')->insert(['id' => 1, 'name' => 'Temporarily offline router']);
        $customer->updateQuietly(['router_id' => 1]);
        $this->travelTo(now()->setDate(2026, 12, 1)->startOfDay());
        $mikrotik = Mockery::mock(MikroTikService::class);
        $mikrotik->shouldReceive('disconnectPppUser')->once()->ordered()->andThrow(new \RuntimeException('Router offline'));
        $mikrotik->shouldReceive('disconnectPppUser')->once()->ordered()->andReturn(1);
        $this->app->instance(MikroTikService::class, $mikrotik);

        $this->artisan('isp:suspend-expired')->assertFailed();
        $this->assertDatabaseHas('radcheck', ['username' => $customer->username, 'attribute' => 'Auth-Type', 'value' => 'Reject']);
        $this->assertNull($customer->fresh()->expiry_suspended_for);
        $this->artisan('isp:suspend-expired')->assertSuccessful();
        $this->assertSame('2026-11-30', $customer->fresh()->expiry_suspended_for->toDateString());
    }
    public function test_bandwidth_renewal_defaults_to_today_plus_thirty_and_accepts_a_selected_date(): void
    {
        $branch = $this->branch();
        $customer = $this->customer($branch, ['expires_at' => today()->addDays(90)]);
        $this->actingAs($this->user($branch), 'isp')
            ->post(route('isp.customers.renew', $customer))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(today()->addDays(30)->toDateString(), $customer->fresh()->expires_at->toDateString());
        $this->post(route('isp.customers.renew', $customer), ['expires_at' => '2027-03-01'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('2027-03-01', $customer->fresh()->expires_at->toDateString());
        $this->post(route('isp.customers.renew', $customer), ['expires_at' => '2026-10-01'])
            ->assertSessionHasErrors('expires_at');
    }

    public function test_partner_optional_expiry_and_distinct_same_day_renewals_are_recorded(): void
    {
        [, $branch, $package, $customer] = $this->partnerSetup();
        $this->actingAs($this->user($branch), 'isp');
        foreach ([1, 2] as $attempt) {
            $this->post(route('isp.partners.renew', $customer), [
                'package_id' => $package->id, 'request_key' => (string) \Illuminate\Support\Str::uuid(),
                'expires_at' => '2026-12-15',
            ])->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertSame('2026-12-15', $customer->fresh()->expires_at->toDateString());
        $this->assertDatabaseCount('isp_service_periods', 3);
    }

}
