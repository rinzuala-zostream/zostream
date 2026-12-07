<?php

namespace App\Services\Chat;

use App\Models\SessionTokenModel;
use Kreait\Firebase\Database\Transaction;
use RuntimeException;
use Throwable;

final class ChatAtomicPublicationService
{
    public function __construct(private readonly ChatService $chat, private readonly ChatRestrictedFirebaseClientFactory $clients) {}

    public function publish(array $actor, string $room, array $payload, SessionTokenModel $session): array
    {
        $body = trim((string) $payload['body']);
        abort_unless($body !== '', 422, 'Enter a message.');
        $state = $this->chat->room($room, (string) $actor['uid'], true);
        $bundle = app(ChatPublicationCapabilityIssuer::class)->issueBundle($session, (string) $actor['uid'], $room);
        $pub = $this->clients->client($bundle['publisher'], 'publisher');
        $coord = $this->clients->client($bundle['coordinator'], 'coordinator');
        $alloc = $this->clients->client($bundle['allocator'], 'allocator');
        $request = strtolower((string) $payload['request_id']);
        $reply = null;
        if ($replyId = $payload['reply_to_id'] ?? null) {
            $original = $this->chat->message($room, (string) $replyId);
            abort_if(($original['deleted'] ?? false), 422, 'This reply target is unavailable.');
            $reply = ['id' => $original['id'], 'user_id' => $original['sender_id'],
                'display_name' => $original['sender_name'], 'is_admin' => $original['sender_is_admin'] ?? false,
                'body' => ($original['spoiler'] ?? false) ? null : ($original['body'] ?? null),
                'spoiler' => (bool) ($original['spoiler'] ?? false), 'deleted' => false];
        }
        $suggestion = isset($payload['movie_suggestion'])
            ? $this->chat->movie((string) $payload['movie_suggestion']['id'], (bool) ($payload['isChildMode'] ?? false), (bool) ($payload['age_restriction'] ?? false))
            : null;
        $invitation = null;
        if (isset($payload['room_invite'])) {
            abort_unless(in_array($state['room_type'] ?? null, ['global', 'movie', 'episode'], true), 422);
            $target = $this->chat->room((string) $payload['room_invite']['room_id'], (string) $actor['uid']);
            abort_unless(($target['creator_id'] ?? '') === $actor['uid'] && empty($target['content_type']), 403);
            $invitation = ['room_id' => (string) $payload['room_invite']['room_id'], 'room_name' => $target['room_name'] ?? null, 'active' => true];
        }
        if (isset($payload['moment'])) {
            abort_unless(in_array($payload['moment']['content_id'], array_filter([$state['content_id'] ?? null, $state['content_num'] ?? null]), true)
                && ($state['content_type'] ?? null) === ($payload['moment']['content_type'] ?? null), 422,
                'This movie moment belongs to another title.');
        }
        $root = "chat_v1/rooms/$room";
        $known = $pub->getReference("chat_v1/room_requests/$room/{$actor['uid']}/$request")->getValue();
        if ($known !== null) {
            \App\Jobs\PromoteChatPublication::dispatch($room, (string) $known);
            return $this->chat->publicMessage($pub->getReference("$root/messages/$known")->getValue(), $actor['uid']);
        }
        $leaseRef = $coord->getReference("$root/publication_lease");
        $lease = null;
        $deadline = microtime(true) + 6.0;
        do {
            $lease = null;
            $coord->runTransaction(function (Transaction $tx) use ($leaseRef, &$lease, $bundle): void {
                $old = $tx->snapshot($leaseRef)->getValue() ?: ['fence' => 0, 'expires_at' => 0];
                if ((int) ($old['expires_at'] ?? 0) > now()->valueOf()) return;
                $lease = ['owner' => $bundle['publisher']['publisher'], 'fence' => (int) ($old['fence'] ?? 0) + 1, 'expires_at' => now()->addSeconds(5)->valueOf()];
                $tx->set($leaseRef, $lease);
            });
            if ($lease === null) usleep(250000);
        } while ($lease === null && microtime(true) < $deadline);
        abort_unless($lease, 409, 'Chat publication is busy.');
        try {
            $cursorRef = $alloc->getReference('chat_v1/last_cursor'); $cursor = 0;
            $alloc->runTransaction(function (Transaction $tx) use ($cursorRef, &$cursor): void {
                $cursor = max((int) $tx->snapshot($cursorRef)->getValue() + 1, (int) floor(microtime(true) * 1000000));
                $tx->set($cursorRef, $cursor);
            });
            $old = $pub->getReference("$root/publication")->getValue() ?: ['version'=>0,'cursor'=>0,'unread_seq'=>0,'change_seq'=>0];
            $version = (int) $old['version'] + 1; $unread = (int) $old['unread_seq'] + 1; $change = (int) $old['change_seq'] + 1; $id = (string) $cursor;
            $digestData = ['actor'=>$actor['uid'],'body'=>$body,'request'=>$request,'room'=>$room,'session'=>$bundle['publisher']['session']]; ksort($digestData);
            $digest = hash('sha256', json_encode($digestData, JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
            $common = ['message_id'=>$id,'request_id'=>$request,'request_hash'=>$digest,'sender_id'=>$actor['uid'],'session_id'=>$bundle['publisher']['session'],'room_id'=>$room,'publication_version'=>$version,'publication_fence'=>$lease['fence']];
            $message = $common + ['id'=>$id,'client_op_id'=>$request,'body'=>$body,'kind'=>'message','cursor'=>$cursor,'revision'=>$cursor,'deleted'=>false,
                'sender_is_admin'=>(bool) ($actor['is_admin'] ?? false), 'spoiler'=>(bool) ($payload['spoiler'] ?? false),
                'reply_to_id'=>$payload['reply_to_id'] ?? null, 'reply'=>$reply, 'suggestion'=>$suggestion,
                'invitation'=>$invitation, 'moment'=>$payload['moment'] ?? null,
                'created_at_iso'=>now()->utc()->toIso8601String(),'sender_name'=>$actor['name']];
            unset($message['message_id'],$message['request_id']);
            $key = static fn (int $n): string => str_pad((string) $n, 20, '0', STR_PAD_LEFT);
            $patch = ["chat_v1/room_message_index/$room/{$key($cursor)}"=>['sender_id'=>$actor['uid'],'deleted'=>false],"$root/messages/$id"=>$message,"chat_v1/room_requests/$room/{$actor['uid']}/$request"=>$id,"chat_v1/request_commits/$room/{$actor['uid']}/$request"=>$common,"$root/publication"=>['version'=>$version,'expected_version'=>$old['version'],'cursor'=>$cursor,'message_id'=>$id,'request_id'=>$request,'actor'=>$actor['uid'],'session'=>$bundle['publisher']['session'],'digest'=>$digest,'fence'=>$lease['fence'],'unread_seq'=>$unread,'change_seq'=>$change,'unread_key'=>$key($unread),'change_key'=>$key($cursor)],"$root/state/publication_version"=>$version,"$root/last_message_id"=>$id,"$root/state/sync_cursor"=>$cursor,"$root/state/unread_event_cursor"=>$unread,"$root/state/change_event_cursor"=>$change,"$root/unread_events/{$key($unread)}"=>$common+['kind'=>'created','deleted'=>false,'cursor'=>$unread],"$root/change_events/{$key($cursor)}"=>$common+['kind'=>'created','cursor'=>$cursor,'sequence'=>$change,'revision'=>$cursor],"chat_v1/publication_outbox/$room/$id"=>$common+['status'=>'pending','kind'=>'room_notification','cursor'=>$cursor]];
            $pub->getReference()->update($patch);
            \App\Jobs\PromoteChatPublication::dispatch($room, (string) $id);
            return $this->chat->publicMessage($message, $actor['uid']);
        } catch (Throwable $e) {
            $known = $pub->getReference("chat_v1/room_requests/$room/{$actor['uid']}/$request")->getValue();
            if ($known !== null) {
                \App\Jobs\PromoteChatPublication::dispatch($room, (string) $known);
                return $this->chat->publicMessage($pub->getReference("$root/messages/$known")->getValue(), $actor['uid']);
            }
            throw $e;
        }
    }
}
