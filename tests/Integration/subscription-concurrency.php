<?php
// Deliberately standalone: never reads DB credentials from .env or uses a production DB.
// Usage: php tests/Integration/subscription-concurrency.php /tmp/zostream-lifecycle-mariadb.sock
require dirname(__DIR__, 2).'/vendor/autoload.php';

use App\Models\New\PaymentHistory;
use App\Services\SubscriptionLifecycleService;
use Carbon\Carbon;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

$socket = $argv[1] ?? '';
if ($socket !== '/tmp/zostream-lifecycle-mariadb.sock') throw new RuntimeException('Only the isolated test socket is permitted.');
foreach (['APP_ENV'=>'testing','DB_CONNECTION'=>'sqlite','DB_DATABASE'=>':memory:','DB_URL'=>''] as $name=>$value) {
    putenv($name.'='.$value); $_ENV[$name]=$value; $_SERVER[$name]=$value;
}
putenv('APP_CONFIG_CACHE=/tmp/zostream-lifecycle-no-config.php');
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['database.default'=>'mysql','database.connections.mysql'=>[
    'driver'=>'mysql','unix_socket'=>$socket,'host'=>'localhost','port'=>3306,
    'database'=>'zostream_lifecycle_test','username'=>'root','password'=>'',
    'charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci','prefix'=>'','strict'=>true,
], 'cache.default'=>'array','session.driver'=>'array','queue.default'=>'sync']);
DB::purge('mysql');
if (DB::connection('mysql')->getDatabaseName() !== 'zostream_lifecycle_test'
    || DB::connection('mysql')->getConfig('unix_socket') !== $socket) {
    throw new RuntimeException('Unsafe integration connection rejected.');
}
Schema::swap(DB::connection('mysql')->getSchemaBuilder());
Carbon::setTestNow(Carbon::parse('2026-11-29 15:12:34','Asia/Kolkata'));

if (($argv[2] ?? '') === 'worker') {
    $service=app(SubscriptionLifecycleService::class);
    // Two independent connection/process callers exercise the same settlement used by polling/webhooks.
    $service->settle(PaymentHistory::findOrFail((int)$argv[3]));
    exit;
}
$pdo = new PDO('mysql:unix_socket='.$socket, 'root', '', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE DATABASE IF NOT EXISTS zostream_lifecycle_test');
// This script owns only the specifically named throwaway schema.
Schema::dropAllTables();
Schema::create('user',function(Blueprint $t){$t->id('num');$t->string('uid')->unique();});
Schema::create('n_plans',function(Blueprint $t){$t->id();$t->string('name');$t->string('device_type');$t->integer('duration_days');$t->timestamps();});
Schema::create('n_subscriptions',function(Blueprint $t){$t->id();$t->string('user_id');$t->unsignedBigInteger('plan_id');$t->dateTime('start_at');$t->dateTime('end_at');$t->boolean('is_active');$t->timestamps();});
Schema::create('n_payment_histories',function(Blueprint $t){$t->id();$t->string('user_id');$t->unsignedBigInteger('plan_id');$t->unsignedBigInteger('subscription_id')->nullable();$t->string('movie_id')->nullable();$t->string('payment_gateway');$t->string('transaction_id');$t->string('status');$t->dateTime('payment_date')->nullable();$t->dateTime('expiry_date')->nullable();$t->json('meta')->nullable();$t->timestamps();});
(require dirname(__DIR__,2).'/database/migrations/2026_11_29_000001_add_subscription_lifecycle_ledger.php')->up();
DB::table('user')->insert([['uid'=>'duplicate'],['uid'=>'distinct'],['uid'=>'rollback']]);
DB::table('n_plans')->insert(['id'=>22,'name'=>'Thla 1','device_type'=>'mobile','duration_days'=>30]);
function purchase(string $uid,string $id): PaymentHistory {
    return PaymentHistory::create(['user_id'=>$uid,'plan_id'=>22,'payment_gateway'=>'razorpay','transaction_id'=>$id,'status'=>'pending','expiry_date'=>now()->subDays(20),'meta'=>[]]);
}
function race(array $ids,string $socket): void {
    $children=[];
    foreach($ids as $id) {
        $p=new Process([PHP_BINARY,__FILE__,$socket,'worker',(string)$id],dirname(__DIR__,2));
        $p->setTimeout(30);$p->start();$children[]=$p;
    }
    foreach($children as $p) { $p->wait(); if(!$p->isSuccessful()) throw new RuntimeException($p->getErrorOutput().$p->getOutput()); }
}
function check(bool $condition,string $message): void {if(!$condition)throw new RuntimeException($message);echo 'PASS '.$message.PHP_EOL;}
$p=purchase('duplicate','one-order');race(array_fill(0,8,$p->id),$socket);
check(DB::table('n_subscription_grants')->where('user_id','duplicate')->count()===1,'8 simultaneous same-payment settlements produce one grant');
check(DB::table('n_subscriptions')->where('user_id','duplicate')->value('end_at')==='2026-12-29 15:12:34','same-payment race grants exactly 30 days');
$ids=[];for($i=0;$i<6;$i++)$ids[]=purchase('distinct','order-'.$i)->id;
race($ids,$socket);
check(DB::table('n_subscriptions')->where('user_id','distinct')->count()===1,'6 simultaneous first purchases share one category entitlement');
check(DB::table('n_subscriptions')->where('user_id','distinct')->value('end_at')==='2027-05-28 15:12:34','6 distinct purchases grant 180 days without lost updates');
check(DB::table('n_subscription_grants')->where('user_id','distinct')->count()===6,'each distinct order claims one immutable grant');
$rollback=purchase('rollback','retry');
try {DB::transaction(function()use($rollback){app(SubscriptionLifecycleService::class)->settle($rollback);throw new RuntimeException('rollback');});} catch(RuntimeException $e){if($e->getMessage()!=='rollback')throw $e;}
race([$rollback->id,$rollback->id],$socket);
check(DB::table('n_subscription_grants')->where('user_id','rollback')->count()===1,'rollback then parallel retries grant once');
foreach(DB::select("EXPLAIN SELECT * FROM user WHERE uid='distinct' FOR UPDATE") as $row) echo 'Account EXPLAIN: '.json_encode($row).PHP_EOL;
foreach(DB::select("EXPLAIN SELECT * FROM n_subscriptions WHERE user_id='distinct' AND is_active=1 AND end_at>'2026-11-29 15:12:34' ORDER BY end_at DESC FOR UPDATE") as $row) echo 'Entitlement EXPLAIN: '.json_encode($row).PHP_EOL;
echo 'Database: '.DB::selectOne('SELECT VERSION() AS v')->v.PHP_EOL;
