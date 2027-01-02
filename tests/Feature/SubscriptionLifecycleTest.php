<?php

namespace Tests\Feature;

use App\Models\New\PaymentHistory;
use App\Models\New\Plan;
use App\Models\New\Subscription;
use App\Services\SubscriptionLifecycleService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SubscriptionLifecycleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // No production/default connection is allowed in this destructive fixture.
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Carbon::setTestNow(Carbon::parse('2026-11-29 15:12:34', 'Asia/Kolkata'));
        Schema::create('user', function (Blueprint $t) { $t->id('num'); $t->string('uid')->unique(); });
        Schema::create('n_plans', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('device_type'); $t->integer('duration_days'); $t->decimal('price')->default(100);
            $t->boolean('is_active')->default(true); $t->timestamps();
        });
        Schema::create('n_subscriptions', function (Blueprint $t) {
            $t->id(); $t->string('user_id'); $t->unsignedBigInteger('plan_id');
            $t->dateTime('start_at'); $t->dateTime('end_at'); $t->boolean('is_active'); $t->timestamps();
        });
        Schema::create('n_payment_histories', function (Blueprint $t) {
            $t->id(); $t->string('user_id'); $t->unsignedBigInteger('plan_id');
            $t->unsignedBigInteger('subscription_id')->nullable(); $t->string('movie_id')->nullable();
            $t->string('payment_gateway'); $t->string('transaction_id'); $t->string('status');
            foreach (['device_type','app_payment_type','currency','payment_method','payment_type'] as $name) $t->string($name)->nullable();
            $t->decimal('amount')->default(0);
            $t->dateTime('payment_date')->nullable(); $t->dateTime('expiry_date')->nullable();
            $t->json('meta')->nullable(); $t->timestamps();
        });
        Schema::create('n_devices', function (Blueprint $t) {
            $t->id(); $t->string('user_id'); $t->unsignedBigInteger('subscription_id')->nullable();
            $t->string('device_token'); $t->string('device_type'); $t->boolean('is_owner_device')->default(true);
            $t->string('status')->default('active'); $t->dateTime('last_activity')->nullable(); $t->timestamps();
        });
        (require database_path('migrations/2026_11_29_000001_add_subscription_lifecycle_ledger.php'))->up();
        (require database_path('migrations/2027_01_02_000003_track_shared_isp_subscription_access.php'))->up();
        (require database_path('migrations/2027_01_02_000002_index_isp_subscription_ownership.php'))->up();
        DB::table('user')->insert([['uid' => 'alice'], ['uid' => 'bob']]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public static function plans(): array
    {
        $cases = [];
        foreach ([[7,[19,20,21,39]], [30,[22,23,24,40]], [120,[25,26,27,41]], [180,[28,29,30,42]], [365,[31,32,33,43]]] as [$days,$ids]) {
            foreach ($ids as $id) $cases['plan '.$id] = [$id,$days];
        }
        return $cases;
    }

    private function plan(int $id = 22, int $days = 30, string $type = 'mobile'): Plan
    {
        $plan = new Plan(['name' => 'Test', 'device_type' => $type, 'duration_days' => $days]);
        $plan->id = $id; $plan->save();
        return $plan;
    }

    private function payment(Plan $plan, string $id, array $extra = []): PaymentHistory
    {
        return PaymentHistory::create($extra + ['user_id' => 'alice', 'plan_id' => $plan->id,
            'payment_gateway' => 'razorpay', 'transaction_id' => $id, 'status' => 'pending',
            'expiry_date' => now()->subDays(10), 'meta' => []]);
    }

    #[DataProvider('plans')]
    public function test_all_twenty_plans_preserve_activation_timestamp(int $id, int $days): void
    {
        $plan = $this->plan($id, $days);
        $s = app(SubscriptionLifecycleService::class)->settle($this->payment($plan, 'purchase'));
        $this->assertSame($id, (int) $s->plan_id);
        $this->assertSame('2026-11-29 15:12:34', $s->start_at->toDateTimeString());
        $this->assertSame(now()->addDays($days)->toDateTimeString(), $s->end_at->toDateTimeString());
        $this->assertSame($days, DB::table('n_subscription_grants')->value('duration_days'));
        $this->assertArrayNotHasKey('expiry_mode', $s->toArray());
        $this->assertSame('November 29, 2026', $s->toArray()['start_at']);
    }

    public function test_distinct_delayed_out_of_order_orders_accumulate_and_replays_do_not(): void
    {
        $service = app(SubscriptionLifecycleService::class);
        $plan = $this->plan();
        $old = $this->payment($plan, 'old'); $new = $this->payment($plan, 'new');
        $s = $service->settle($new);
        Carbon::setTestNow(now()->addDay());
        $s = $service->settle($old);
        $service->settle($old); $service->settle($new);
        $this->assertSame('2027-01-28 15:12:34', $s->end_at->toDateTimeString());
        $this->assertSame('2026-11-29 15:12:34', $s->start_at->toDateTimeString());
        $this->assertDatabaseCount('n_subscription_grants', 2);
        $this->assertDatabaseCount('n_subscriptions', 1);
    }

    public function test_expired_period_and_exact_boundary_preserve_history(): void
    {
        $service = app(SubscriptionLifecycleService::class); $plan = $this->plan();
        $old = $service->settle($this->payment($plan, 'first'));
        Carbon::setTestNow($old->end_at);
        $this->assertFalse($old->isActive());
        $this->assertFalse(Subscription::currentlyActive()->exists());
        $new = $service->settle($this->payment($plan, 'second'));
        $this->assertNotSame($old->id, $new->id);
        $this->assertTrue($new->start_at->eq(now()));
        $this->assertDatabaseCount('n_subscriptions', 2);
    }

    public function test_legacy_day_access_is_preserved_on_exact_renewal_and_future_rows_are_inaccessible(): void
    {
        $plan = $this->plan();
        $old = Subscription::create(['user_id'=>'alice','plan_id'=>$plan->id,'start_at'=>now()->subDay(),
            'end_at'=>now()->subHour(),'is_active'=>true]);
        $this->assertTrue($old->isActive());
        $this->assertTrue(Subscription::currentlyActive()->exists());
        $s = app(SubscriptionLifecycleService::class)->settle($this->payment($plan, 'renew'));
        $this->assertSame('2026-12-30 00:00:00', $s->end_at->toDateTimeString());
        $s->update(['start_at'=>now()->addDay()]);
        $this->assertFalse($s->isActive());
        $this->assertFalse(Subscription::currentlyActive()->exists());
    }

    public function test_plan_changes_use_new_duration_and_device_categories_are_independent(): void
    {
        $service = app(SubscriptionLifecycleService::class); $plan = $this->plan();
        $s = $service->settle($this->payment($plan, 'first'));
        $changed = $service->settle($this->payment($this->plan(25,120), 'upgrade'));
        $this->assertSame($s->id, $changed->id);
        $this->assertTrue($changed->end_at->eq(now()->addDays(150)));
        $tv = $service->settle($this->payment($this->plan(24,30,'tv'), 'tv'));
        $this->assertNotSame($s->id, $tv->id);
        $this->assertTrue($tv->end_at->eq(now()->addDays(30)));
        $plan->update(['duration_days'=>7]);
        $this->assertSame(30, DB::table('n_subscription_grants')->orderBy('id')->value('duration_days'));
    }

    public function test_provider_and_complimentary_overrides_never_shorten_paid_time(): void
    {
        $service = app(SubscriptionLifecycleService::class); $plan = $this->plan(31,365);
        $s = $service->settle($this->payment($plan,'paid'));
        $end = $s->end_at->copy();
        foreach (['provider','complimentary','manual'] as $kind) {
            $result=$service->grant('alice',$plan,$kind,hash('sha256',$kind),['kind'=>$kind,'end'=>now()->addDays(10)]);
            $this->assertTrue($result->end_at->eq($end));
        }
        $later=$end->copy()->addDays(10)->setTime(17,23,45);
        $result=$service->grant('alice',$plan,'amazon_iap',hash('sha256','amazon'),['kind'=>'provider','end'=>$later]);
        $this->assertTrue($result->end_at->eq($later));
    }

    public function test_wifi_multiplan_order_lines_are_separate_and_idempotent(): void
    {
        $service=app(SubscriptionLifecycleService::class);
        foreach ([$this->plan(),$this->plan(24,30,'tv')] as $plan) {
            $p=$this->payment($plan,'wifi-order',['meta'=>['provider'=>'zostream_wifi','subscription_origin'=>'zostream_wifi_connection']]);
            $benefit=$service->settle($p); $service->settle($p);
            $this->assertSame('2026-12-28 23:59:59',$benefit->end_at->toDateTimeString());
        }
        $this->assertDatabaseCount('n_subscription_grants',2);
        $this->assertDatabaseCount('n_subscriptions',2);
    }

    public function test_rollback_leaves_no_grant_and_retry_grants_once(): void
    {
        $service=app(SubscriptionLifecycleService::class); $p=$this->payment($this->plan(),'retry');
        try {
            DB::transaction(function () use ($service,$p) { $service->settle($p); throw new \RuntimeException('rollback'); });
        } catch (\RuntimeException $e) { $this->assertSame('rollback',$e->getMessage()); }
        $this->assertDatabaseCount('n_subscription_grants',0);
        $this->assertSame('pending',$p->fresh()->status);
        $service->settle($p); $service->settle($p);
        $this->assertDatabaseCount('n_subscription_grants',1);
    }

    public function test_refunded_payment_and_cross_account_replay_are_rejected(): void
    {
        $service=app(SubscriptionLifecycleService::class); $plan=$this->plan();
        $service->settle($this->payment($plan,'same'));
        try { $service->settle($this->payment($plan,'same',['user_id'=>'bob'])); $this->fail('Ownership replay accepted'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(409,$e->getStatusCode()); }
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->settle($this->payment($plan,'refund',['status'=>'refunded']));
    }
    private function paymentController(): \App\Http\Controllers\New\PaymentController
    {
        $streams=\Mockery::mock(\App\Http\Controllers\NewStreamController::class);
        $streams->shouldReceive('renew')->andReturn(response()->json(['status'=>'success']));
        $razor=\Mockery::mock(\App\Http\Controllers\RazorpayController::class);
        $razor->shouldReceive('checkPaymentStatus')->andReturn(response()->json(['success'=>true,'data'=>[
            'state'=>'COMPLETED','order'=>['amount'=>10000,'currency'=>'INR','notes'=>['user_id'=>'alice','plan_id'=>'22']]
        ]]));
        $invoice=\Mockery::mock(\App\Services\InvoiceService::class)->makePartial();
        $invoice->shouldReceive('sendWhatsAppInvoice')->andReturn(true);
        $this->app->instance(\App\Services\InvoiceService::class,$invoice);
        return new \App\Http\Controllers\New\PaymentController(
            new \App\Http\Controllers\New\SubscriptionController($razor,$streams),
            \Mockery::mock(\App\Http\Controllers\CashFreeController::class),
            \Mockery::mock(\App\Http\Controllers\PhonePeSdkV2Controller::class),$razor,$streams,$invoice);
    }

    private function owner(string $type='mobile'): void
    {
        DB::table('n_devices')->insert(['user_id'=>'alice','device_type'=>$type,'device_token'=>'owner-'.$type,'is_owner_device'=>true,'status'=>'active']);
    }

    public function test_polling_a_stale_pending_object_after_settlement_is_a_no_op(): void
    {
        $controller=$this->paymentController(); $this->owner(); $plan=$this->plan();
        $payment=$this->payment($plan,'race');
        $method=new \ReflectionMethod($controller,'processGatewayPayment');
        $first=$method->invoke($controller,$payment,true);
        $second=$method->invoke($controller,$payment,true);
        $this->assertFalse($first['already_processed']); $this->assertTrue($second['already_processed']);
        $this->assertDatabaseCount('n_subscription_grants',1);
        $this->assertSame(now()->addDays(30)->toDateTimeString(),Subscription::first()->end_at->toDateTimeString());
    }

    public function test_payment_polling_uses_actual_activation_and_ignores_checkout_expiry(): void
    {
        $controller=$this->paymentController(); $this->owner(); $plan=$this->plan();
        $this->payment($plan,'poll');
        $request=\Illuminate\Http\Request::create('/payments/process?user_id=alice&device_id=owner-mobile&device_type=mobile','POST');
        $response=$controller->processUserPayments($request);
        $this->assertSame('success',$response->getData(true)['status']);
        $this->assertTrue(Subscription::first()->end_at->eq(now()->addDays(30)));
    }

    public function test_razorpay_fallback_renews_instead_of_replacing_existing_period(): void
    {
        $controller=$this->paymentController(); $this->owner(); $plan=$this->plan();
        $existing=app(SubscriptionLifecycleService::class)->settle($this->payment($plan,'first'));
        config(['razorpay.live.key_secret'=>'test-secret']);
        $response=$controller->verifyRazorpaySubscriptionPayment(new \Illuminate\Http\Request([
            'auth_user_id'=>'alice','plan_id'=>22,'razorpay_order_id'=>'fallback','razorpay_payment_id'=>'payment',
            'razorpay_signature'=>hash_hmac('sha256','fallback|payment','test-secret'),
        ]));
        $this->assertSame(200,$response->getStatusCode(),$response->getContent());
        $this->assertTrue($existing->fresh()->end_at->eq(now()->addDays(60)));
        $this->assertTrue($existing->fresh()->start_at->eq(now()));
    }

    public function test_apple_renewal_preserves_remaining_time_and_receipt_replay_is_idempotent(): void
    {
        $controller=$this->paymentController(); $this->owner(); $plan=$this->plan();
        app(SubscriptionLifecycleService::class)->settle($this->payment($plan,'first'));
        $priorAllowlist = config('services.apple_server.allowed_user_ids');
        config(['services.apple_server.allowed_user_ids' => ['alice']]);
        $verify=\Mockery::mock(\App\Services\AppleSubscriptionVerifier::class);
        $verify->shouldReceive('verify')->once()->andReturn(['type'=>'Non-Renewing Subscription']);
        $this->app->instance(\App\Services\AppleSubscriptionVerifier::class,$verify);
        try {
            $request=new \Illuminate\Http\Request(['user_id'=>'alice','plan_id'=>22,'transaction_id'=>'apple','device_id'=>'owner-mobile']);
            $response=$controller->processAppleIapSubscription($request);
            $this->assertSame(200,$response->getStatusCode(),$response->getContent());
            $this->assertSame(200,$controller->processAppleIapSubscription($request)->getStatusCode());
            $this->assertTrue(Subscription::first()->end_at->eq(now()->addDays(60)));
            $this->assertDatabaseCount('n_subscription_grants',2);
        } finally { config(['services.apple_server.allowed_user_ids' => $priorAllowlist]); }
    }

    public function test_amazon_provider_expiry_preserves_explicit_time(): void
    {
        $controller=$this->paymentController(); $this->owner('tv'); $plan=$this->plan(24,30,'tv');
        $plan->update(['name'=>'Thla 1']);
        config(['services.amazon_iap.parent_sku'=>'parent','services.amazon_iap.term_skus.month'=>'month']);
        $end=now()->addDays(41)->setTime(17,23,45);
        $method=new \ReflectionMethod($controller,'activateAmazonSubscription');
        $response=$method->invoke($controller,['user_id'=>'alice','plan_id'=>24,'receipt_id'=>'amazon',
            'parent_sku'=>'parent','term_sku'=>'month','device_id'=>'owner-tv','amazon_user_id'=>'amazon-user'],
            ['productType'=>'SUBSCRIPTION','renewalDate'=>$end->getTimestampMs()]);
        $this->assertSame(200,$response->getStatusCode(),$response->getContent());
        $this->assertTrue(Subscription::first()->end_at->eq($end));
    }

    public function test_payment_history_uses_actual_subscription_fields_and_replays_once(): void
    {
        $plan=$this->plan();
        $existing=app(SubscriptionLifecycleService::class)->settle($this->payment($plan,'first'));
        $controller=new \App\Http\Controllers\New\PaymentHistoryController();
        $request=new \Illuminate\Http\Request(['subscription_id'=>$existing->id,'user_id'=>'alice',
            'amount'=>100,'status'=>'success','transaction_id'=>'manual-renew']);
        foreach ([1,2] as $unused) {
            $response=$controller->store($request);
            $this->assertSame(200,$response->getStatusCode(),$response->getContent());
        }
        $this->assertTrue($existing->fresh()->end_at->eq(now()->addDays(60)));
        $this->assertDatabaseCount('n_subscription_grants',2);
    }

    public function test_failed_and_pending_confirmations_do_not_extend_or_remove_existing_access(): void
    {
        $controller=$this->paymentController(); $plan=$this->plan();
        $existing=app(SubscriptionLifecycleService::class)->settle($this->payment($plan,'paid'));
        $failed=$this->payment($plan,'failed');
        $method=new \ReflectionMethod($controller,'processGatewayPayment');
        $method->invoke($controller,$failed,false);
        $this->assertSame('failed',$failed->fresh()->status);
        $this->assertTrue($existing->fresh()->end_at->eq(now()->addDays(30)));
        $this->assertDatabaseCount('n_subscription_grants',1);
    }

    public function test_wifi_webhook_settles_both_lines_and_paid_qr_status_without_duplicate_grants(): void
    {
        $controller=$this->paymentController();$this->owner();$this->owner('tv');
        foreach ([$this->plan(),$this->plan(24,30,'tv')] as $plan) {
            $this->payment($plan,'wifi-hook',['meta'=>['provider'=>'zostream_wifi','subscription_origin'=>'zostream_wifi_connection']]);
        }
        $reference=\Mockery::mock();$reference->shouldReceive('update')->twice();
        $database=\Mockery::mock();$database->shouldReceive('getReference')->with('qr_sessions/ABCDEFGHIJKLMNOPQRSTUV')->twice()->andReturn($reference);
        (new \ReflectionProperty($controller,'firebaseDatabase'))->setValue($controller,$database);
        config(['razorpay.webhook_secret'=>'hook-secret']);
        $payload=['event'=>'order.paid','payload'=>['order'=>['entity'=>['id'=>'wifi-hook','notes'=>['token'=>'ABCDEFGHIJKLMNOPQRSTUV']]]]];
        $body=json_encode($payload);
        $request=\Illuminate\Http\Request::create('/hook','POST',[],[],[],[
            'CONTENT_TYPE'=>'application/json','HTTP_X_RAZORPAY_SIGNATURE'=>hash_hmac('sha256',$body,'hook-secret')],$body);
        foreach ([1,2] as $unused) {
            $response=$controller->razorpayWebhook($request);
            $this->assertSame(200,$response->getStatusCode(),$response->getContent());
            $this->assertTrue($response->getData(true)['qr_updated']);
        }
        $this->assertSame(2,PaymentHistory::where('status','success')->count());
        $this->assertDatabaseCount('n_subscription_grants',2);
        $this->assertDatabaseCount('n_subscriptions',2);
    }

    public function test_emergency_grant_pause_does_not_remove_existing_access_or_replay_success(): void
    {
        $service=app(SubscriptionLifecycleService::class);$plan=$this->plan();$p=$this->payment($plan,'first');
        $existing=$service->settle($p);
        config(['subscriptions.grants_enabled'=>false]);
        $this->assertTrue($existing->isActive());$this->assertSame($existing->id,$service->settle($p)->id);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $service->settle($this->payment($plan,'paused'));
    }

    public function test_scheduled_future_period_is_preserved_and_new_purchase_starts_now(): void
    {
        $plan=$this->plan();
        $future=Subscription::create(['user_id'=>'alice','plan_id'=>$plan->id,'start_at'=>now()->addDays(50),
            'end_at'=>now()->addDays(80),'is_active'=>true,'expiry_mode'=>'instant']);
        $new=app(SubscriptionLifecycleService::class)->settle($this->payment($plan,'purchase-now'));
        $this->assertNotSame($future->id,$new->id);
        $this->assertTrue($new->start_at->eq(now()));$this->assertTrue($new->isActive());
        $this->assertTrue($future->fresh()->end_at->eq(now()->addDays(80)));
        $this->assertFalse($future->fresh()->isActive());
    }

    public function test_admin_list_prioritizes_active_access_before_pagination_and_preserves_timestamps(): void
    {
        $plan=$this->plan();
        $base=['user_id'=>'alice','plan_id'=>$plan->id,'start_at'=>now()->subDays(3),
            'end_at'=>now()->addDays(27),'expiry_mode'=>'instant'];
        Subscription::create($base+['is_active'=>false,'created_at'=>now()->addDay()]);
        Subscription::create(array_replace($base,['is_active'=>true,'end_at'=>now()->subSecond(),'created_at'=>now()]));
        $active=Subscription::create($base+['is_active'=>true,'created_at'=>now()->subDay()]);
        Subscription::create(array_replace($base,['is_active'=>true,'start_at'=>now()->addDay(),'created_at'=>now()]));
        $controller=new \App\Http\Controllers\New\SubscriptionController(
            \Mockery::mock(\App\Http\Controllers\RazorpayController::class),
            \Mockery::mock(\App\Http\Controllers\NewStreamController::class));
        $request=\Illuminate\Http\Request::create('/subscriptions','GET',[
            'user_id'=>'alice','per_page'=>1,'active_first'=>1,'include_timestamps'=>1]);
        $response=$controller->index($request);
        $this->assertSame(200,$response->getStatusCode(),$response->getContent());
        $page=$response->getData(true)['data'];
        $this->assertSame(4,$page['total']);
        $this->assertSame($active->id,$page['data'][0]['id']);
        $this->assertSame('Active',$page['data'][0]['access_status']);
        $this->assertSame('2026-11-26 15:12:34',$page['data'][0]['start_at']);
        $this->assertSame('2026-12-26 15:12:34',$page['data'][0]['end_at']);
        $legacy=$controller->index(\Illuminate\Http\Request::create('/subscriptions','GET',['user_id'=>'alice','sort_by'=>'id','sort_direction'=>'asc']));
        $this->assertSame('November 26, 2026',$legacy->getData(true)['data']['data'][0]['start_at']);
        $this->assertArrayNotHasKey('access_status',$legacy->getData(true)['data']['data'][0]);
    }

    private function ispCustomer(?string $phone = '9876543210', int $id = 71): \App\Isp\Models\Customer
    {
        if (! Schema::hasColumn('user', 'auth_phone')) {
            Schema::table('user', fn (Blueprint $t) => $t->string('auth_phone')->nullable());
            DB::table('user')->where('uid', 'alice')->update(['auth_phone' => '9876543210']);
        }
        if (! Plan::find(22)) $this->plan(22, 30, 'mobile');
        if (! Plan::find(24)) $this->plan(24, 30, 'tv');
        $customer = new \App\Isp\Models\Customer([
            'phone' => $phone, 'status' => 'active', 'expires_at' => today()->addDays(30),
        ]);
        $customer->id = $id;
        $customer->setRelation('package', new \App\Isp\Models\Package(['includes_zostream' => true]));
        return $customer;
    }

    public function test_isp_renewal_shares_one_row_and_suspension_restores_paid_access(): void
    {
        $customer = $this->ispCustomer();
        $paid = app(SubscriptionLifecycleService::class)->settle($this->payment($this->plan(23, 7), 'paid-before-isp'));
        $paidSnapshot = $paid->accessSnapshot();
        $service = app(\App\Isp\Services\ZoStreamSubscriptionService::class);
        $first = $service->activateComplimentaryAccess($customer);
        $this->assertSame($paid->id, $first['subscriptions'][0]->id);
        $this->assertDatabaseCount('n_subscriptions', 2); // One mobile and one TV.
        $this->assertSame($paidSnapshot, $paid->fresh()->isp_access['independent']);
        $this->assertSame(23, $paid->fresh()->plan_id);
        $this->assertSame($customer->expires_at->toDateString(), $paid->fresh()->end_at->toDateString());
        $customer->expires_at = today()->addDays(5);
        $service->activateComplimentaryAccess($customer);
        $this->assertSame($paidSnapshot, $paid->fresh()->accessSnapshot());
        $customer->status = 'suspended';
        $service->activateComplimentaryAccess($customer);
        $this->assertTrue($paid->fresh()->isActive());
        $this->assertSame($paidSnapshot, $paid->fresh()->accessSnapshot());
        $this->assertFalse($first['subscriptions'][1]->fresh()->is_active);
        $customer->status = 'active';
        $customer->expires_at = today()->addDays(30);
        $restored = $service->activateComplimentaryAccess($customer);
        $this->assertSame($paid->id, $restored['subscriptions'][0]->id);
        $this->assertDatabaseCount('n_subscriptions', 2);
        $this->assertSame($paidSnapshot, $paid->fresh()->isp_access['independent']);
    }

    public function test_retail_purchase_after_isp_activation_reuses_the_row_without_buying_from_isp_expiry(): void
    {
        $customer = $this->ispCustomer();
        $service = app(\App\Isp\Services\ZoStreamSubscriptionService::class);
        $owned = $service->activateComplimentaryAccess($customer)['subscriptions'];
        $payment = $this->payment($this->plan(23, 7), 'paid-after-isp');
        $paid = app(SubscriptionLifecycleService::class)->settle($payment);
        $this->assertSame($owned[0]->id, $paid->id);
        $this->assertSame(now()->addDays(7)->toDateTimeString(), $paid->independentView()->end_at->toDateTimeString());
        $this->assertSame(now()->addDays(7)->toDateTimeString(), $payment->fresh()->expiry_date->toDateTimeString());
        $this->assertDatabaseCount('n_subscriptions', 2);
        $customer->expires_at = today()->subDay();
        $service->activateComplimentaryAccess($customer);
        $this->assertTrue($paid->fresh()->isActive());
        $this->assertSame(23, $paid->fresh()->plan_id);
        $this->assertFalse($owned[1]->fresh()->is_active);
        $this->assertSame(now()->addDays(7)->toDateTimeString(), $paid->fresh()->end_at->toDateTimeString());
    }

    public function test_missing_phone_warns_and_removes_only_the_isp_benefit(): void
    {
        $customer = $this->ispCustomer();
        $service = app(\App\Isp\Services\ZoStreamSubscriptionService::class);
        $owned = $service->activateComplimentaryAccess($customer)['subscriptions'];
        $paid = app(SubscriptionLifecycleService::class)->settle($this->payment($this->plan(23, 7), 'phone-removed'));
        $paidSnapshot = $paid->independentView()->accessSnapshot();
        $customer->phone = null;
        $result = $service->activateComplimentaryAccess($customer);
        $this->assertNotEmpty($result['warning']);
        $this->assertSame([], $result['subscriptions']);
        $this->assertTrue($owned[0]->fresh()->isActive());
        $this->assertFalse($owned[1]->fresh()->is_active);
        $this->assertSame($paidSnapshot, $paid->fresh()->accessSnapshot());
        $this->assertFalse($paid->fresh()->isp_access['benefits'][$customer->id]['is_active']);
    }

    public function test_two_isp_customers_share_one_row_but_can_revoke_their_own_benefits(): void
    {
        $first = $this->ispCustomer();
        $second = $this->ispCustomer(id: 72);
        $service = app(\App\Isp\Services\ZoStreamSubscriptionService::class);
        $one = $service->activateComplimentaryAccess($first)['subscriptions'];
        $two = $service->activateComplimentaryAccess($second)['subscriptions'];
        $this->assertSame($one[0]->id, $two[0]->id);
        $this->assertDatabaseCount('n_subscriptions', 2);
        $first->status = 'suspended';
        $service->activateComplimentaryAccess($first);
        $this->assertTrue($one[0]->fresh()->isActive());
        $this->assertFalse($one[0]->fresh()->isp_access['benefits'][71]['is_active']);
        $this->assertTrue($one[0]->fresh()->isp_access['benefits'][72]['is_active']);
        $second->setRelation('package', new \App\Isp\Models\Package(['includes_zostream' => false]));
        $service->activateComplimentaryAccess($second);
        $this->assertFalse($two[0]->fresh()->is_active);
    }

    public function test_radius_sync_keeps_internet_active_and_warns_when_phone_is_missing(): void
    {
        $customer = $this->ispCustomer();
        Schema::create('customers', function (Blueprint $t): void {
            $t->id(); $t->string('username'); $t->text('password'); $t->string('status'); $t->string('phone')->nullable();
            $t->date('expires_at'); $t->string('mikrotik_id')->nullable();
            $t->dateTime('last_synced_at')->nullable(); $t->timestamps();
        });
        foreach (['radcheck', 'radreply'] as $table) {
            Schema::create($table, function (Blueprint $t): void {
                $t->id(); $t->string('username'); $t->string('attribute'); $t->string('op'); $t->string('value');
            });
        }
        $stored = \App\Isp\Models\Customer::withoutEvents(fn () => \App\Isp\Models\Customer::create([
            'username' => 'isp-test', 'password' => 'secret', 'status' => 'active',
            'expires_at' => today()->addDays(30),
        ]));
        $customer->exists = true;
        $customer->id = $stored->id;
        $customer->username = $stored->username;
        $customer->password = 'secret';
        $customer->setRelation('router', null);
        $mikrotik = \Mockery::mock(\App\Isp\Services\MikroTikService::class);
        $radius = new \App\Isp\Services\RadiusService($mikrotik);
        $this->assertTrue($radius->syncCustomer($customer)['active']);
        $owned = Subscription::where('user_id', 'alice')->get();
        $this->assertCount(2, $owned);
        $customer->phone = null;
        $result = $radius->syncCustomer($customer);
        $this->assertTrue($result['active']);
        $this->assertNull($result['activation_error']);
        $this->assertNotEmpty($customer->zoStreamWarning);
        $this->assertDatabaseHas('radcheck', ['username' => 'isp-test', 'attribute' => 'Cleartext-Password']);
        $this->assertFalse($owned[0]->fresh()->is_active);
    }

    public function test_unmixed_legacy_isp_access_can_be_deactivated_safely(): void
    {
        $customer = $this->ispCustomer();
        $plan = Plan::findOrFail(22);
        $legacy = app(SubscriptionLifecycleService::class)->grant('alice', $plan, 'isp_complimentary',
            hash('sha256', 'isp:'.$customer->id.':22:'.$customer->expires_at->toDateTimeString()),
            ['kind' => 'complimentary', 'end' => $customer->expires_at->copy()->endOfDay(), 'inclusive_end' => true]);
        $customer->status = 'suspended';
        app(\App\Isp\Services\ZoStreamSubscriptionService::class)->activateComplimentaryAccess($customer);
        $this->assertFalse($legacy->fresh()->is_active);
        $this->assertDatabaseHas('n_subscription_grants', [
            'subscription_id' => $legacy->id, 'source' => 'isp_customer:'.$customer->id, 'kind' => 'isp',
        ]);
    }

    public function test_legacy_isp_benefit_merged_into_paid_access_is_never_deactivated(): void
    {
        $customer = $this->ispCustomer();
        $plan = Plan::findOrFail(22);
        $lifecycle = app(SubscriptionLifecycleService::class);
        $paid = $lifecycle->settle($this->payment($plan, 'legacy-paid'));
        $legacy = $lifecycle->grant('alice', $plan, 'isp_complimentary',
            hash('sha256', 'isp:'.$customer->id.':22:'.$customer->expires_at->toDateTimeString()),
            ['kind' => 'complimentary', 'end' => $customer->expires_at->copy()->endOfDay(), 'inclusive_end' => true]);
        $this->assertSame($paid->id, $legacy->id);
        $before = $paid->fresh()->getAttributes();
        $customer->status = 'suspended';
        app(\App\Isp\Services\ZoStreamSubscriptionService::class)->activateComplimentaryAccess($customer);
        $this->assertSame($before, $paid->fresh()->getAttributes());
        $this->assertTrue($paid->fresh()->isActive());
    }

    public function test_independent_override_survives_isp_changes_on_the_same_row(): void
    {
        $customer = $this->ispCustomer();
        $service = app(\App\Isp\Services\ZoStreamSubscriptionService::class);
        $owned = $service->activateComplimentaryAccess($customer)['subscriptions'][0];
        app(SubscriptionLifecycleService::class)->record($owned, hash('sha256', 'independent-admin-override'), 'admin', 'manual',
            null, $owned->start_at, $owned->effectiveEndAt());
        $before = $owned->fresh()->accessSnapshot();
        $customer->status = 'suspended';
        $service->activateComplimentaryAccess($customer);
        $this->assertSame($before, $owned->fresh()->accessSnapshot());
        $customer->status = 'active';
        $customer->expires_at = today()->addDays(7);
        $renewed = $service->activateComplimentaryAccess($customer)['subscriptions'][0];
        $this->assertSame($owned->id, $renewed->id);
        $this->assertSame($before, $owned->fresh()->accessSnapshot());
    }

    public function test_subscription_api_prefers_paid_access_over_a_newer_isp_benefit(): void
    {
        $customer = $this->ispCustomer();
        Schema::create('n_plan_features', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('plan_id'); $t->boolean('is_active');
            $t->integer('sort_order'); $t->string('feature');
        });
        $paid = app(SubscriptionLifecycleService::class)->settle($this->payment(Plan::findOrFail(22), 'api-paid'));
        $this->travelTo(now()->addMinute());
        app(\App\Isp\Services\ZoStreamSubscriptionService::class)->activateComplimentaryAccess($customer);
        $response = app(\App\Http\Controllers\New\SubscriptionController::class)->getByUser(
            \Illuminate\Http\Request::create('/subscriptions/user/alice', 'GET', ['device_type' => 'mobile']), 'alice',
        );
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($paid->id, $response->getData(true)['id']);
    }

    public function test_removing_a_legacy_isp_phone_revokes_only_its_verified_isp_access(): void
    {
        $customer = $this->ispCustomer();
        $customer->syncOriginalAttribute('phone');
        $legacy = app(SubscriptionLifecycleService::class)->grant('alice', Plan::findOrFail(22), 'isp_complimentary',
            hash('sha256', 'isp:'.$customer->id.':22:'.$customer->expires_at->toDateTimeString()),
            ['kind' => 'complimentary', 'end' => $customer->expires_at->copy()->endOfDay(), 'inclusive_end' => true]);
        $customer->phone = null;
        $result = app(\App\Isp\Services\ZoStreamSubscriptionService::class)->activateComplimentaryAccess($customer);
        $this->assertNotEmpty($result['warning']);
        $this->assertFalse($legacy->fresh()->is_active);
    }

    public function test_expired_paid_quality_falls_back_to_isp_and_then_access_expires(): void
    {
        $customer = $this->ispCustomer();
        $paid = app(SubscriptionLifecycleService::class)->settle($this->payment($this->plan(23, 7), 'paid-then-isp'));
        $service = app(\App\Isp\Services\ZoStreamSubscriptionService::class);
        $service->activateComplimentaryAccess($customer);
        $this->assertSame(23, $paid->fresh()->plan_id);
        $this->travelTo(now()->addDays(8));
        $this->artisan('isp:reconcile-streaming-access')->assertSuccessful();
        $this->assertSame(22, $paid->fresh()->plan_id);
        $this->assertTrue($paid->fresh()->isActive());
        $this->travelTo(today()->addDays(23));
        $this->artisan('isp:reconcile-streaming-access')->assertSuccessful();
        $this->assertFalse($paid->fresh()->is_active);
        $this->assertSame(0, Subscription::currentlyActive()->count());
    }

    public function test_paid_renewals_extend_only_paid_time_on_a_shared_row(): void
    {
        $customer = $this->ispCustomer();
        $plan = $this->plan(23, 7);
        $lifecycle = app(SubscriptionLifecycleService::class);
        $paid = $lifecycle->settle($this->payment($plan, 'paid-first'));
        app(\App\Isp\Services\ZoStreamSubscriptionService::class)->activateComplimentaryAccess($customer);
        $second = $lifecycle->settle($this->payment($plan, 'paid-second'));
        $this->assertSame($paid->id, $second->id);
        $this->assertSame(now()->addDays(14)->toDateTimeString(), $second->independentView()->end_at->toDateTimeString());
        $this->assertSame($customer->expires_at->toDateString(), $second->end_at->toDateString());
        $customer->status = 'suspended';
        app(\App\Isp\Services\ZoStreamSubscriptionService::class)->activateComplimentaryAccess($customer);
        $this->assertSame(now()->addDays(14)->toDateTimeString(), $paid->fresh()->end_at->toDateTimeString());
    }

    public function test_admin_date_edit_keeps_paid_boundary_separate_from_isp_access(): void
    {
        $customer = $this->ispCustomer();
        $paid = app(SubscriptionLifecycleService::class)->settle($this->payment($this->plan(23, 7), 'admin-edit'));
        $service = app(\App\Isp\Services\ZoStreamSubscriptionService::class);
        $service->activateComplimentaryAccess($customer);
        $end = today()->addDays(3)->toDateString();
        $updated = app(\App\Services\AdminSubscriptionUpdater::class)->update($paid->id, ['end_at' => $end]);
        $this->assertSame($customer->expires_at->toDateString(), $updated->end_at->toDateString());
        $this->assertSame($end, $updated->independentView()->end_at->toDateString());
        $customer->status = 'suspended';
        $service->activateComplimentaryAccess($customer);
        $this->assertSame($end, $paid->fresh()->end_at->toDateString());
        $this->assertTrue($paid->fresh()->isActive());
    }

    public function test_admin_device_switch_retains_isp_access_for_its_original_device_type(): void
    {
        $customer = $this->ispCustomer();
        Schema::create('n_active_streams', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('subscription_id'); $t->string('status'); $t->dateTime('last_ping')->nullable();
        });
        Schema::create('n_stream_events', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('subscription_id'); $t->string('event_type'); $t->json('event_data'); $t->timestamps();
        });
        $paid = app(SubscriptionLifecycleService::class)->settle($this->payment($this->plan(23, 7), 'admin-switch'));
        $this->plan(40, 30, 'browser');
        $service = app(\App\Isp\Services\ZoStreamSubscriptionService::class);
        $service->activateComplimentaryAccess($customer);
        $updated = app(\App\Services\AdminSubscriptionUpdater::class)->update($paid->id, ['plan_id' => 40]);
        $this->assertSame(40, $updated->plan_id);
        $this->assertSame(1, Subscription::activeForUserAndDeviceType('alice', 'mobile')->count());
        $this->assertSame(1, Subscription::activeForUserAndDeviceType('alice', 'browser')->count());
        $customer->status = 'suspended';
        $service->activateComplimentaryAccess($customer);
        $this->assertSame(0, Subscription::activeForUserAndDeviceType('alice', 'mobile')->count());
        $this->assertTrue($updated->fresh()->isActive());
    }

    public function test_a_scheduled_paid_period_uses_the_same_row_as_immediate_isp_access(): void
    {
        $customer = $this->ispCustomer();
        $paid = app(SubscriptionLifecycleService::class)->grant('alice', $this->plan(23, 7), 'manual',
            hash('sha256', 'future-paid'), ['kind' => 'manual', 'start' => now()->addDays(2), 'end' => now()->addDays(9)]);
        $before = $paid->accessSnapshot();
        $this->assertFalse($paid->isActive());
        $subscriptions = app(\App\Isp\Services\ZoStreamSubscriptionService::class)->activateComplimentaryAccess($customer)['subscriptions'];
        $this->assertSame($paid->id, $subscriptions[0]->id);
        $this->assertDatabaseCount('n_subscriptions', 2);
        $this->assertSame(22, $paid->fresh()->plan_id);
        $this->assertTrue($paid->fresh()->isActive());
        $this->assertSame($before, $paid->fresh()->isp_access['independent']);
        $this->travelTo(now()->addDays(3));
        $this->artisan('isp:reconcile-streaming-access')->assertSuccessful();
        $this->assertSame(23, $paid->fresh()->plan_id);
        $this->assertSame(1, Subscription::activeForUserAndDeviceType('alice', 'mobile')->count());
    }

    public function test_older_separate_isp_rows_are_consolidated_without_losing_other_customer_benefits(): void
    {
        $customer = $this->ispCustomer();
        $paid = app(SubscriptionLifecycleService::class)->settle($this->payment($this->plan(23, 7), 'before-collapse'));
        $before = $paid->accessSnapshot();
        $legacy = Subscription::create(['user_id' => 'alice', 'plan_id' => 22, 'start_at' => today(),
            'end_at' => today()->addDays(30)->endOfDay(), 'is_active' => true]);
        app(SubscriptionLifecycleService::class)->record($legacy, hash('sha256', 'old-separate-isp'),
            'isp_customer:72', 'isp', null, today(), null);
        $subscriptions = app(\App\Isp\Services\ZoStreamSubscriptionService::class)->activateComplimentaryAccess($customer)['subscriptions'];
        $this->assertSame($paid->id, $subscriptions[0]->id);
        $this->assertSame(1, Subscription::activeForUserAndDeviceType('alice', 'mobile')->count());
        $this->assertFalse($legacy->fresh()->is_active);
        $this->assertSame($before, $paid->fresh()->isp_access['independent']);
        $customer->status = 'suspended';
        app(\App\Isp\Services\ZoStreamSubscriptionService::class)->activateComplimentaryAccess($customer);
        $this->assertTrue($paid->fresh()->isp_access['benefits'][72]['is_active']);
        $this->assertTrue($paid->fresh()->isActive());
    }

}
