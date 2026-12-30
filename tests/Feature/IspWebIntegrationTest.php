<?php

namespace Tests\Feature;

use App\Http\Controllers\CashFreeController;
use App\Http\Controllers\New\SubscriptionController;
use App\Isp\Models\Branch;
use App\Isp\Models\Customer;
use App\Isp\Models\Package;
use App\Isp\Models\User;
use App\Isp\Services\ZoStreamSubscriptionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class IspWebIntegrationTest extends TestCase
{
    public function test_isp_entry_and_login_are_mounted_under_the_isp_prefix(): void
    {
        $this->get('/isp')->assertRedirect('/isp/dashboard');

        $this->get('/isp/login')
            ->assertOk()
            ->assertSee('ZoStream ISP')
            ->assertSee('/isp-assets/css/admin.css', false);
    }

    public function test_isp_dashboard_uses_its_own_authentication_guard(): void
    {
        $this->get('/isp/dashboard')->assertRedirect(route('isp.login'));
    }

    public function test_isp_login_authenticates_with_the_isolated_guard(): void
    {
        Schema::create('isp_users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role')->default('admin');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->rememberToken();
            $table->timestamps();
        });

        try {
            $user = User::create([
                'name' => 'ISP Admin',
                'email' => 'isp@example.test',
                'password' => Hash::make('secret-password'),
                'role' => 'admin',
                'is_active' => true,
            ]);

            $this->post('/isp/login', [
                'email' => 'isp@example.test',
                'password' => 'secret-password',
            ])->assertRedirect(route('isp.dashboard'));

            $this->assertAuthenticatedAs($user, 'isp');
        } finally {
            Schema::dropIfExists('isp_users');
        }
    }

    public function test_existing_zostream_home_route_is_unchanged(): void
    {
        $this->get('/')->assertOk();
    }

    public function test_isp_checkout_uses_cashfree_through_the_internal_zostream_subscription_flow(): void
    {
        config()->set('cashfree.env', 'SANDBOX');

        $package = new Package(['name' => 'Starter', 'price' => 499]);
        $branch = new Branch(['operator_percentage' => 20, 'ott_deduction' => 0]);
        $customer = new Customer(['name' => 'Test Customer', 'phone' => '9876543210']);
        $customer->setRelation('package', $package);
        $customer->setRelation('branch', $branch);

        $subscriptions = Mockery::mock(SubscriptionController::class);
        $subscriptions->shouldReceive('storeExternalHistory')
            ->once()
            ->with(Mockery::on(function (Request $request): bool {
                return $request->input('phone_number') === '9876543210'
                    && (float) $request->input('amount') === 399.2
                    && $request->input('gateway') === 'cashfree'
                    && $request->header('X-CF-Env') === 'SANDBOX';
            }))
            ->andReturn(response()->json([
                'status' => 'success',
                'gateway' => 'cashfree',
                'payment_session_id' => 'session_isp_test',
                'cashfree_order' => [
                    'order_id' => 'order_isp_test',
                    'order_amount' => 399.2,
                    'order_currency' => 'INR',
                ],
            ], 201));

        $result = (new ZoStreamSubscriptionService($subscriptions))->createOrder($customer, $package);

        $this->assertSame('order_isp_test', $result['cashfree_order']['order_id']);
        $this->assertSame('session_isp_test', $result['payment_session_id']);
    }

    public function test_internet_only_checkout_skips_subscription_history_and_ott_deduction(): void
    {
        config()->set('cashfree.env', 'SANDBOX');
        $package = new Package(['price' => 500, 'includes_zostream' => false]);
        $customer = new Customer(['name' => 'Internet Customer', 'phone' => '+91 98765 43210']);
        $customer->id = 7;
        $customer->setRelation('package', $package);
        $customer->setRelation('branch', new Branch(['operator_percentage' => 20, 'ott_deduction' => 100]));
        $subscriptions = Mockery::mock(SubscriptionController::class);
        $subscriptions->shouldNotReceive('storeExternalHistory');
        $cashfree = $this->mock(CashFreeController::class);
        $cashfree->shouldReceive('createOrder')->once()
            ->with(Mockery::on(fn (Request $request): bool => (float) $request->input('order_amount') === 400.0
                && $request->input('customer_details.customer_phone') === '9876543210'
                && $request->input('order_meta.notify_url') === route('isp.cashfree.webhook')
                && $request->header('X-CF-Env') === 'SANDBOX'
            ))->andReturn(response()->json([
                'status' => 'success',
                'data' => [
                    'order_id' => 'isp_net_test', 'payment_session_id' => 'internet_session',
                    'raw' => ['order_id' => 'isp_net_test', 'order_amount' => 400, 'order_currency' => 'INR'],
                ],
            ]));

        $result = (new ZoStreamSubscriptionService($subscriptions))->createOrder($customer);
        $this->assertSame('isp_net_test', $result['cashfree_order']['order_id']);
        $this->assertSame('internet_session', $result['payment_session_id']);
    }

    public function test_internet_only_activation_needs_no_streaming_account_or_plans(): void
    {
        $customer = new Customer(['phone' => null]);
        $customer->setRelation('package', new Package(['includes_zostream' => false]));
        $service = new ZoStreamSubscriptionService(Mockery::mock(SubscriptionController::class));
        $this->assertSame([
            'user_id' => null, 'user_created' => false, 'subscriptions' => [],
        ], $service->activateComplimentaryAccess($customer));
    }

    public function test_package_benefit_migration_preserves_existing_packages_and_pending_checkouts(): void
    {
        Schema::create('packages', function (Blueprint $table): void {
            $table->id();
        });
        Schema::create('payment_checkouts', function (Blueprint $table): void {
            $table->id();
        });
        try {
            \Illuminate\Support\Facades\DB::table('packages')->insert(['id' => 1]);
            \Illuminate\Support\Facades\DB::table('payment_checkouts')->insert(['id' => 1]);
            $migration = require database_path('migrations/2026_12_30_000001_add_zostream_option_to_isp_packages.php');
            $migration->up();
            $this->assertTrue(Package::findOrFail(1)->includesZoStream());
            $this->assertTrue(\App\Isp\Models\PaymentCheckout::findOrFail(1)->includes_zostream);
            $migration->down();
            $this->assertFalse(Schema::hasColumn('packages', 'includes_zostream'));
            $this->assertFalse(Schema::hasColumn('payment_checkouts', 'includes_zostream'));
        } finally {
            Schema::dropIfExists('payment_checkouts');
            Schema::dropIfExists('packages');
        }
    }
}
