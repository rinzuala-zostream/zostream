<?php

namespace App\Jobs;

use App\Services\Chat\ChatService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

final class PromoteChatPublication implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public string $roomId, public string $messageId)
    {
        if (config('queue.connections.'.config('queue.default').'.driver') === 'sync') {
            $this->onConnection('database');
        }
    }

    public function handle(ChatService $chat): void
    {
        Cache::lock('chat:publication-push:'.hash('sha256', $this->roomId.':'.$this->messageId), 120)
            ->block(5, fn () => $chat->promotePublicationOutbox(1, $this->roomId, $this->messageId));
    }
}
