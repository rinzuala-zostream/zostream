<?php
/** Test-only Laravel HTTP application. Not registered in production bootstrap/routes. */
declare(strict_types=1);
require dirname(__DIR__,3).'/vendor/autoload.php';
require __DIR__.'/Publisher.php';
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use AtomicLeafPoc\Publisher;
use AtomicLeafPoc\Conflict;
use AtomicLeafPoc\InjectedFailure;

if (getenv('APP_ENV')!=='atomic_leaf_poc' || getenv('DB_HOST')!=='127.0.0.1' || getenv('DB_PORT')!=='13316' || !str_starts_with((string)getenv('DB_DATABASE'),'poc_atomic_') || getenv('REDIS_HOST')!=='127.0.0.1' || getenv('REDIS_PORT')!=='16389' || getenv('GOOGLE_CLOUD_PROJECT')!=='demo-zostream') {http_response_code(500);exit('POC boundary rejected');}
$app=Application::configure(basePath:dirname(__DIR__,3))->withProviders([],false)->withRouting(using:function ():void {
 $configure=static function ():void {
  config(['database.default'=>'mysql','database.connections.mysql'=>['driver'=>'mysql','host'=>'127.0.0.1','port'=>13316,'database'=>getenv('DB_DATABASE'),'username'=>'root','password'=>'','charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci','prefix'=>'','strict'=>true], 'database.redis'=>['client'=>'phpredis','default'=>['host'=>'127.0.0.1','port'=>16389,'database'=>0]],'logging.default'=>'single']);
 };
 Route::get('/poc/health',function () use ($configure){$configure();return ['laravel'=>app()->version(),'firebase_sdk'=>Composer\InstalledVersions::getPrettyVersion('kreait/firebase-php'),'sql'=>DB::selectOne('SELECT VERSION() version')->version,'redis'=>Redis::ping(),'gates'=>array_map(fn($key)=>(bool)config('services.chat.'.$key),['realtime_unread_enabled','shared_room_events_enabled','shared_room_events_only','shared_room_events_compatibility_verified','shared_room_events_publication_safe'])];});
 Route::post('/poc/publish',function (Request $request) use ($configure){
  $configure();$auth=DB::table('poc_sessions')->where('token',$request->bearerToken())->first();
  if(!$auth || $request->header('Device-Token')!==$auth->session) return response()->json(['error'=>'Unauthenticated'],401);
  $input=$request->validate(['room'=>'required|regex:/^[a-z0-9-]{1,64}$/','request_id'=>'required|regex:/^[a-zA-Z0-9_-]{1,100}$/','body'=>'required|string|max:4000']);
  // Redis is deliberately advisory. Every actual commit still needs authoritative Firebase fencing.
  $advisory=Redis::set('poc_advisory:'.$input['room'],$auth->worker,'EX',1,'NX');Redis::incr('poc_http_attempts');
  $publisher=new Publisher($input['room'],$auth->actor,$auth->session,$auth->worker);$started=hrtime(true);
  try {$result=$publisher->publish($input['request_id'],$input['body'],$request->input('_fault')==='before_commit');$status=201;}
  catch(Conflict $e){$result=['error'=>$e->getMessage()];$status=409;}
  catch(InjectedFailure $e){$result=['error'=>$e->getMessage()];$status=503;}
  catch(Throwable $e){$result=['error'=>$e->getMessage(),'type'=>get_class($e)];$status=503;}
  $metrics=$publisher->metrics();DB::table('poc_audit')->insert(['request_id'=>$input['request_id'],'actor'=>$auth->actor,'message_id'=>$result['id']??null,'version'=>$result['publication_version']??null,'outcome'=>$status]);
  if ($status===201 && $request->input('_fault')==='after_commit_response_loss') { http_response_code(201); header('Content-Length: 1024'); exit; }
  return response()->json(['data'=>$result,'metrics'=>$metrics,'advisory_lock_acquired'=>(bool)$advisory,'publication_ms'=>(hrtime(true)-$started)/1e6,'worker_pid'=>getmypid()],$status);
 });
})->create();
$app->handleRequest(Request::capture());
