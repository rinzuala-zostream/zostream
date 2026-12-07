<?php

declare(strict_types=1);

namespace AtomicLeafPoc;

use Kreait\Firebase\Factory;
use Kreait\Firebase\Database\Transaction;
use Kreait\Firebase\Http\HttpClientOptions;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/** Disposable adapter only. There is deliberately no unrestricted database accessor/fallback. */
final class Publisher
{
    private array $databases = [];
    public array $operations = [];
    public int $transactions = 0;
    public int $attempts = 0;

    public function __construct(private readonly string $room, private readonly string $actor, private readonly string $session, private readonly string $worker)
    {
        if (!in_array(getenv('FIREBASE_DATABASE_EMULATOR_HOST'), ['127.0.0.1:9004', '127.0.0.1:9005'], true)
            || getenv('GOOGLE_CLOUD_PROJECT') !== 'demo-zostream'
            || getenv('FIREBASE_CREDENTIALS') || getenv('GOOGLE_APPLICATION_CREDENTIALS')
            || !preg_match('/^[a-zA-Z0-9-]{1,100}$/', $room.$actor.$session.$worker)) {
            throw new RuntimeException('Only the pinned demo emulator, without credentials, is permitted.');
        }
    }

    private function database(string $scope): \Kreait\Firebase\Contract\Database
    {
        if (isset($this->databases[$scope])) return $this->databases[$scope];
        $pub = "pub-{$this->room}-{$this->actor}-{$this->session}-{$this->worker}";
        $uid = match ($scope) {'create' => $pub, 'lease' => 'coord-'.$pub, 'allocate' => 'id-'.$pub, default => throw new RuntimeException('Invalid scope')};
        $trace = function (callable $handler): callable {
            return function (RequestInterface $request, array $options) use ($handler) {
                $started = hrtime(true);
                $row = ['method'=>$request->getMethod(), 'path'=>$request->getUri()->getPath(), 'conditional'=>$request->hasHeader('If-Match'), 'payload_bytes'=>$request->getBody()->getSize() ?? strlen((string)$request->getBody())];
                return $handler($request, $options)->then(
                    function (ResponseInterface $response) use ($row,$started): ResponseInterface {
                        $this->operations[] = $row+['status'=>$response->getStatusCode(),'latency_ms'=>(hrtime(true)-$started)/1e6]; return $response;
                    },
                    function ($error) use ($row,$started) {
                        $this->operations[]=$row+['status'=>0,'latency_ms'=>(hrtime(true)-$started)/1e6]; throw $error;
                    }
                );
            };
        };
        return $this->databases[$scope] = (new Factory)->withProjectId('demo-zostream')
            ->withDatabaseUri('https://demo-zostream-default-rtdb.firebaseio.com')
            ->withDatabaseAuthVariableOverride(['uid'=>$uid])
            ->withHttpClientOptions(HttpClientOptions::default()->withTimeout(15.0)->withGuzzleMiddleware($trace,'poc_wire_metrics'))
            ->createDatabase();
    }
    private function millis(): int {return (int) floor(microtime(true)*1000);}
    private function key(int $n): string {return str_pad((string)$n,20,'0',STR_PAD_LEFT);}
    private function digest(string $request, string $body): string
    {
        $value=['room'=>$this->room,'actor'=>$this->actor,'session'=>$this->session,'request'=>$request,'body'=>$body];ksort($value);
        return hash('sha256',json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
    }
    private function known(string $request, string $digest): ?array
    {
        $db=$this->database('create');$row=$db->getReference("chat_v1/request_commits/{$this->room}/{$this->actor}/$request")->getValue();
        if ($row===null) return null;
        if (!hash_equals($row['request_hash'],$digest)) throw new Conflict('Request ID content conflict');
        $record=$db->getReference("chat_v1/rooms/{$this->room}/messages/{$row['message_id']}")->getValue();
        if (!$record || $record['request_hash']!==$digest) throw new RuntimeException('Committed identity has no matching canonical record');
        return ['id'=>(string)$row['message_id'],'publication_version'=>$row['publication_version'],'idempotent'=>true,'record'=>$record];
    }
    private function acquire(): ?array
    {
        $db=$this->database('lease');$ref=$db->getReference("chat_v1/rooms/{$this->room}/publication_lease");$result=null;++$this->transactions;
        $db->runTransaction(function (Transaction $tx) use ($ref,&$result): void {
            $old=$tx->snapshot($ref)->getValue();
            if ((int)$old['expires_at']>$this->millis()) return;
            $result=['owner'=>"pub-{$this->room}-{$this->actor}-{$this->session}-{$this->worker}",'fence'=>(int)$old['fence']+1,'expires_at'=>$this->millis()+1000];
            $tx->set($ref,$result);
        });
        return $result;
    }
    private function release(array $lease): void
    {
        $db=$this->database('lease');$ref=$db->getReference("chat_v1/rooms/{$this->room}/publication_lease");++$this->transactions;
        try {$db->runTransaction(function (Transaction $tx) use ($ref,$lease): void {
            $old=$tx->snapshot($ref)->getValue();
            if ($old['owner']===$lease['owner'] && $old['fence']===$lease['fence']) $tx->set($ref,array_replace($old,['expires_at'=>0]));
        });} catch (Throwable) { /* Expiry, not Redis, releases a lost lease; no other writer fallback. */ }
    }
    private function cursor(): int
    {
        $db=$this->database('allocate');$ref=$db->getReference('chat_v1/last_cursor');$cursor=0;++$this->transactions;
        $db->runTransaction(function (Transaction $tx) use ($ref,&$cursor): void {
            $cursor=max((int)$tx->snapshot($ref)->getValue()+1,(int)floor(microtime(true)*1e6));$tx->set($ref,$cursor);
        });return $cursor;
    }
    public function publish(string $request, string $body, bool $failBefore=false): array
    {
        $digest=$this->digest($request,$body);$last=null;
        for ($attempt=0;$attempt<80;++$attempt) {
            ++$this->attempts;$lease=null;
            try {
                if ($known=$this->known($request,$digest)) return $known;
                if (!($lease=$this->acquire())) {usleep(25000);continue;}
                if ($known=$this->known($request,$digest)) return $known;
                $db=$this->database('create');$r="chat_v1/rooms/{$this->room}";$old=$db->getReference("$r/publication")->getValue();$cursor=$this->cursor();$id=(string)$cursor;
                $version=(int)$old['version']+1;$unread=(int)$old['unread_seq']+1;$change=(int)$old['change_seq']+1;
                $header=['version'=>$version,'expected_version'=>$old['version'],'cursor'=>$cursor,'message_id'=>$id,'request_id'=>$request,'actor'=>$this->actor,'session'=>$this->session,'digest'=>$digest,'fence'=>$lease['fence'],'unread_seq'=>$unread,'change_seq'=>$change,'unread_key'=>$this->key($unread),'change_key'=>$this->key($cursor)];
                $common=['message_id'=>$id,'request_id'=>$request,'request_hash'=>$digest,'sender_id'=>$this->actor,'session_id'=>$this->session,'room_id'=>$this->room,'publication_version'=>$version,'publication_fence'=>$lease['fence']];
                $record=$common+['id'=>$id,'client_op_id'=>$request,'body'=>$body,'kind'=>'message','cursor'=>$cursor,'revision'=>$cursor,'deleted'=>false,'spoiler'=>false,'created_at_iso'=>gmdate('Y-m-d\TH:i:s\Z'),'sender_name'=>'Synthetic Alice'];unset($record['message_id'],$record['request_id']);
                $patch=["chat_v1/room_message_index/{$this->room}/".$this->key($cursor)=>['sender_id'=>$this->actor,'deleted'=>false],"$r/messages/$id"=>$record,"chat_v1/room_requests/{$this->room}/{$this->actor}/$request"=>$id,"chat_v1/request_commits/{$this->room}/{$this->actor}/$request"=>$common,"$r/publication"=>$header,"$r/state/publication_version"=>$version,"$r/last_message_id"=>$id,"$r/state/sync_cursor"=>$cursor,"$r/state/unread_event_cursor"=>$unread,"$r/state/change_event_cursor"=>$change,"$r/unread_events/".$this->key($unread)=>$common+['kind'=>'created','deleted'=>false,'cursor'=>$unread],"$r/change_events/".$this->key($cursor)=>$common+['kind'=>'created','cursor'=>$cursor,'sequence'=>$change,'revision'=>$cursor],"chat_v1/publication_outbox/{$this->room}/$id"=>$common+['status'=>'pending','kind'=>'room_notification','cursor'=>$cursor]];
                if ($failBefore) throw new InjectedFailure('Injected failure before atomic PATCH');
                $db->getReference()->update($patch);
                return ['id'=>$id,'publication_version'=>$version,'idempotent'=>false,'record'=>$record];
            } catch (Conflict|InjectedFailure $e) {throw $e;}
            catch (Throwable $e) {
                $last=$e;
                // Includes Rules rejection after fencing and a successful commit with lost response.
                if ($known=$this->known($request,$digest)) return $known;
                usleep(25000);
            } finally {if($lease!==null)$this->release($lease);}
        }
        throw new RuntimeException('Bounded POC retries exhausted',0,$last);
    }
    public function metrics(): array
    {
        $get=0;$conditional=0;$patch=0;$bytes=0;$history=0;$members=0;
        foreach($this->operations as $row) {$get+=($row['method']==='GET');$conditional+=$row['conditional'];$patch+=($row['method']==='PATCH');$bytes+=$row['payload_bytes'];$members+=(bool)preg_match('~/members(?:\.json)?$~',$row['path']);$history+=(bool)preg_match('~/messages(?:\.json)?$~',$row['path']);}
        return ['firebase_gets'=>$get,'conditional_writes'=>$conditional,'rules_guarded_patch_attempts'=>$patch,'transaction_calls'=>$this->transactions,'serialized_request_payload_bytes'=>$bytes,'full_member_reads'=>$members,'full_history_reads'=>$history,'attempts'=>$this->attempts,'operations'=>$this->operations];
    }
}
final class Conflict extends RuntimeException {}
final class InjectedFailure extends RuntimeException {}
