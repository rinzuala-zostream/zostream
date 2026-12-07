<?php
declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';
require dirname(__DIR__, 2).'/app/Services/Chat/ChatRestrictedFirebaseClientFactory.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Chat\ChatRestrictedFirebaseClientFactory;
use Kreait\Firebase\Factory;

$host = '127.0.0.1:9014';
$room = 'php-restricted-proof';
$session = hash('sha256', '41:dev-a');
$publisher = 'cp-'.str_repeat('a', 40);
$cap = ['actor'=>'alice','room'=>$room,'session'=>$session,'operation'=>'create','scope'=>'create','publisher'=>$publisher,'expires_at'=>(int) floor(microtime(true)*1000)+60000,'revoked'=>false];
$cap['proof'] = hash_hmac('sha256', implode('|', [$cap['actor'],$cap['room'],$cap['session'],$cap['operation'],$cap['publisher'],$cap['expires_at']]), (string) config('app.key'));
$scoped = static function (array $base, string $operation) : array {
    $base['operation'] = $operation; $base['scope'] = $operation;
    $base['proof'] = hash_hmac('sha256', implode('|', [$base['actor'],$base['room'],$base['session'],$base['operation'],$base['publisher'],$base['expires_at']]), (string) config('app.key'));
    return $base;
};
$leaseCapability = $scoped($cap, 'lease');
$allocatorCapability = $scoped($cap, 'allocate');
$base = "http://$host";
$put = static function (string $path, mixed $value) use ($base): void {
    $context = stream_context_create(['http'=>['method'=>'PATCH','header'=>"Authorization: Bearer owner\r\nContent-Type: application/json\r\n",'content'=>json_encode($value, JSON_THROW_ON_ERROR),'ignore_errors'=>true]]);
    $raw = file_get_contents($base.'/'.$path.'.json?ns=demo-zostream-default-rtdb', false, $context);
    preg_match('/\s(\d{3})\s/', $http_response_header[0] ?? '', $match);
    $status = (int) ($match[1] ?? 0);
    if ($status !== 200) throw new RuntimeException("Fixture setup failed: $status $raw");
};
$put('', [
    "chat_v1/rooms/$room/state"=>['active'=>true,'can_send'=>true,'room_type'=>'global','publication_version'=>0,'sync_cursor'=>1,'unread_event_cursor'=>0,'change_event_cursor'=>0],
    "chat_v1/rooms/$room/publication"=>['version'=>0,'cursor'=>1,'message_id'=>'1','unread_seq'=>0,'change_seq'=>0],
    "chat_v1/rooms/$room/publication_lease"=>['owner'=>'none','fence'=>0,'expires_at'=>0],
    "chat_v1/rooms/$room/members/alice"=>['active'=>true,'can_send'=>true],
    "chat_v1/access/alice/$session"=>['expires_at'=>(int) floor(microtime(true)*1000)+3600000,'revoked'=>false],
    'chat_v1/last_cursor'=>(int) floor(microtime(true)*1000000),
    "chat_v1/publication_capabilities/$publisher"=>$cap,
    "chat_v1/publication_capabilities/coord-$publisher"=>$leaseCapability,
    "chat_v1/publication_capabilities/id-$publisher"=>$allocatorCapability,
]);
putenv('FIREBASE_DATABASE_EMULATOR_HOST='.$host);
putenv('GOOGLE_CLOUD_PROJECT=demo-zostream');
config(['firebase.database_url'=>'https://demo-zostream-default-rtdb.firebaseio.com','firebase.project_id'=>'demo-zostream','firebase.credentials'=>'']);
$factory = new ChatRestrictedFirebaseClientFactory;
$publisherDb = $factory->client($cap, 'publisher');
$coordinatorDb = $factory->client($leaseCapability, 'coordinator');
$allocatorDb = $factory->client($allocatorCapability, 'allocator');
if ($publisherDb->getReference("chat_v1/rooms/$room/publication")->getValue()['version'] !== 0) throw new RuntimeException('Restricted PHP client read failed');
$leaseRef = $coordinatorDb->getReference("chat_v1/rooms/$room/publication_lease");
$lease = $leaseRef->getValue();
$lease['owner'] = $publisher; $lease['fence'] = (int) $lease['fence'] + 1; $lease['expires_at'] = (int) floor(microtime(true)*1000) + 3000;
$leaseRef->set($lease);
$denied = false;
try { $publisherDb->getReference("chat_v1/publication_capabilities/$publisher")->set($cap); } catch (Throwable) { $denied = true; }
if (!$denied) throw new RuntimeException('Registry write was not denied');
foreach ([[], array_merge($cap,['revoked'=>true]), array_merge($cap,['expires_at'=>0]), array_merge($cap,['publisher'=>'cp-'.str_repeat('b',40)]), array_merge($cap,['actor'=>'mallory'])] as $invalid) {
    try { $factory->client($invalid, 'publisher'); throw new RuntimeException('Invalid capability accepted'); } catch (RuntimeException $e) { if ($e->getMessage() === 'Invalid capability accepted') throw $e; }
}
foreach (['publisher','coordinator','allocator'] as $scope) {
    $db = $factory->client($scope === 'publisher' ? $cap : ($scope === 'coordinator' ? $leaseCapability : $allocatorCapability), $scope);
    if (!$db instanceof \Kreait\Firebase\Contract\Database) throw new RuntimeException('Wrong restricted client type');
}
echo json_encode(['all_passed'=>true,'cases'=>8,'sdk'=>'8.6.0']).PHP_EOL;
