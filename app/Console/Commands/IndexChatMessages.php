<?php

namespace App\Console\Commands;

use App\Services\Chat\ChatMessageIndex;
use Illuminate\Console\Command;

class IndexChatMessages extends Command
{
    protected $signature = 'chat:index-messages {room : Canonical room ID, e.g. global or movie-12}';

    protected $description = 'Warm the server-only unread metadata index for an existing chat room';

    public function handle(ChatMessageIndex $index): int
    {
        $room = (string) $this->argument('room');
        if (! preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $room)) {
            $this->error('Invalid room ID.');

            return self::FAILURE;
        }
        $index->ensure($room);
        $this->info('Chat unread index ready: '.$room);

        return self::SUCCESS;
    }
}
