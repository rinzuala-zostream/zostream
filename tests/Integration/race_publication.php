<?php
declare(strict_types=1);

// Test-only helper. Input is a JSON file; all Firebase access is pinned to the
// local demo Emulator and the publication client is always capability-scoped.
require dirname(__DIR__, 2).'/vendor/autoload.php';
require dirname(__DIR__, 2).'/app/Services/Chat/ChatRestrictedFirebaseClientFactory.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Services\Chat\ChatRestrictedFirebaseClientFactory;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Database\Transaction;
$diag = static function (string $stage, array $extra = []): void { fwrite(STDERR, json_encode(['ts'=>microtime(true),'stage'=>$stage]+$extra, JSON_UNESCAPED_SLASHES).PHP_EOL); };

if ($argc !== 2 || !is_file($argv[1])) throw new RuntimeException('Expected one JSON input file.');
$input = json_decode((string) file_get_contents($argv[1]), true, 32, JSON_THROW_ON_ERROR);
$cap = $input['capability'] ?? [];
$room = (string) ($input['room'] ?? ($cap['room'] ?? ''));
$requestId = (string) ($input['request_id'] ?? 'race-revocation-publication');
$body = (string) ($input['body'] ?? 'stale capability publication');
$fence = (int) ($input['fence'] ?? 0);
if (!in_array(getenv('FIREBASE_DATABASE_EMULATOR_HOST'), ['127.0.0.1:9000','127.0.0.1:9005','127.0.0.1:9006'], true) || getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-zostream') throw new RuntimeException('Local demo Emulator required.');

$factory = new ChatRestrictedFirebaseClientFactory;
$diag('capability_validation_start');
$publisher = $factory->client($cap, 'publisher');
$diag('restricted_client_constructed');
$trusted = (new Factory)->withProjectId('demo-zostream')->withDatabaseUri((string) config('firebase.database_url'))->createDatabase();
$prefix = "chat_v1/rooms/$room";
$statePaths = [
    $prefix,
    "chat_v1/room_message_index/$room",
    "chat_v1/room_requests/$room/{$cap['actor']}",
    "chat_v1/request_commits/$room/{$cap['actor']}",
    "chat_v1/publication_outbox/$room",
    'chat_v1/last_cursor',
    "chat_v1/access/{$cap['actor']}/{$cap['session']}",
    "chat_v1/session_revocations/{$cap['actor']}/{$cap['session']}",
];
$before = [];
foreach ($statePaths as $path) $before[$path] = $trusted->getReference($path)->getValue();
$diag('firebase_access_verification_complete');
$expires = (int) $cap['expires_at'];
$result = ['publication_attempted'=>false,'capability_expired'=>$expires <= now()->valueOf(),'capability_remaining_ms'=>max(0,$expires-now()->valueOf()),'fence_valid'=>$fence > 0,'access_lease'=>$before["chat_v1/access/{$cap['actor']}/{$cap['session']}"] ?? null,'revocation_tombstone'=>$before["chat_v1/session_revocations/{$cap['actor']}/{$cap['session']}"] ?? null,'permission_denied'=>false,'firebase_response'=>null,'publication_state_unchanged'=>false];
if ($result['capability_expired']) throw new RuntimeException('Capability is expired; refusing test.');
$digestPayload=['room'=>$room,'actor'=>$cap['actor'],'session'=>$cap['session'],'request'=>$requestId,'body'=>$body];
ksort($digestPayload);
$digest = hash('sha256', json_encode($digestPayload, JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
$old = $trusted->getReference("$prefix/publication")->getValue();
$diag('lease_fence_input', ['fence'=>$fence]);
$allocatedCursor = (int) $trusted->getReference('chat_v1/last_cursor')->getValue();
if ($allocatedCursor <= (int) ($old['cursor'] ?? 0)) {
    throw new RuntimeException('Test fixture has no preallocated publication cursor.');
}
$cursor = $allocatedCursor;
$version = (int)$old['version'] + 1; $unread=(int)$old['unread_seq']+1; $change=(int)$old['change_seq']+1; $mid=(string)$cursor; $key=static fn(int $n): string => str_pad((string)$n,20,'0',STR_PAD_LEFT);
$common=['message_id'=>$mid,'request_id'=>$requestId,'request_hash'=>$digest,'sender_id'=>$cap['actor'],'session_id'=>$cap['session'],'room_id'=>$room,'publication_version'=>$version,'publication_fence'=>$fence];
$record=$common+['id'=>$mid,'client_op_id'=>$requestId,'body'=>$body,'kind'=>'message','cursor'=>$cursor,'revision'=>$cursor,'deleted'=>false,'spoiler'=>false,'created_at_iso'=>gmdate('Y-m-d\TH:i:s\Z'),'sender_name'=>'Race Alice']; unset($record['message_id'],$record['request_id']);
$patch=["chat_v1/room_message_index/$room/{$key($cursor)}"=>['sender_id'=>$cap['actor'],'deleted'=>false],"$prefix/messages/$mid"=>$record,"chat_v1/room_requests/$room/{$cap['actor']}/$requestId"=>$mid,"chat_v1/request_commits/$room/{$cap['actor']}/$requestId"=>$common,"$prefix/publication"=>['version'=>$version,'expected_version'=>$old['version'],'cursor'=>$cursor,'message_id'=>$mid,'request_id'=>$requestId,'actor'=>$cap['actor'],'session'=>$cap['session'],'digest'=>$digest,'fence'=>$fence,'unread_seq'=>$unread,'change_seq'=>$change,'unread_key'=>$key($unread),'change_key'=>$key($cursor)],"$prefix/state/publication_version"=>$version,"$prefix/last_message_id"=>$mid,"$prefix/state/sync_cursor"=>$cursor,"$prefix/state/unread_event_cursor"=>$unread,"$prefix/state/change_event_cursor"=>$change,"$prefix/unread_events/{$key($unread)}"=>$common+['kind'=>'created','deleted'=>false,'cursor'=>$unread],"$prefix/change_events/{$key($cursor)}"=>$common+['kind'=>'created','cursor'=>$cursor,'sequence'=>$change,'revision'=>$cursor],"chat_v1/publication_outbox/$room/$mid"=>$common+['status'=>'pending','kind'=>'room_notification','cursor'=>$cursor]];
try { $result['publication_attempted']=true; $publisher->getReference()->update($patch); $result['firebase_response']='accepted'; } catch (Throwable $e) { $result['permission_denied']=str_contains(strtolower($e->getMessage()),'permission') || str_contains(strtolower($e->getMessage()),'401'); $result['firebase_response']=get_class($e).': '.$e->getMessage(); }
$diag('atomic_patch_complete', ['permission_denied'=>$result['permission_denied'],'response'=>$result['firebase_response']]);
$after=[]; foreach ($statePaths as $path) $after[$path]=$trusted->getReference($path)->getValue(); $result['publication_state_unchanged']=$before[$prefix] === $after[$prefix]; $result['before']=$before; $result['after']=$after; echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
