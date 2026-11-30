<?php

namespace Tests\Unit;

use App\Http\Controllers\FCMNotificationController;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class NotificationImagePayloadTest extends TestCase
{
    public function test_topic_poster_enables_ios_attachment_and_preserves_android_and_title_routing(): void
    {
        $message = $this->message(null, 'all', 'https://cdn.example.com/poster.webp', 'movie-123');

        $this->assertSame('all', $message['topic']);
        $this->assertSame('New movie', $message['notification']['title']);
        $this->assertSame('Streaming now', $message['notification']['body']);
        $this->assertSame('https://cdn.example.com/poster.webp', $message['notification']['image']);
        $this->assertSame('https://cdn.example.com/poster.webp', $message['apns']['fcm_options']['image']);
        $this->assertSame(1, $message['apns']['payload']['aps']['mutable-content']);
        $this->assertSame('default', $message['apns']['payload']['aps']['sound']);
        $this->assertSame('high', $message['android']['priority']);
        $this->assertSame('zostream_notifications', $message['android']['notification']['channel_id']);
        $this->assertSame('PRIORITY_HIGH', $message['android']['notification']['notification_priority']);
        $this->assertSame('default', $message['android']['notification']['sound']);
        $this->assertSame('movie-123', $message['data']['key']);
        $this->assertSame('movie-123', $message['data']['movie_id']);
    }

    public function test_missing_image_uses_plain_notification_without_running_the_extension(): void
    {
        foreach ([null, ''] as $image) {
            $message = $this->message(null, null, $image, 'episode-parent');
            $this->assertSame('all', $message['topic']);
            $this->assertArrayNotHasKey('image', $message['notification']);
            $this->assertArrayNotHasKey('fcm_options', $message['apns']);
            $this->assertArrayNotHasKey('mutable-content', $message['apns']['payload']['aps']);
            $this->assertSame('episode-parent', $message['data']['key']);
        }
    }

    public function test_explicit_movie_payload_keeps_legacy_routing_without_using_episode_id(): void
    {
        $message = $this->message('device', null, null, null, ['movie_id' => 'series-1', 'content_id' => 'episode-2', 'content_type' => 'episode']);
        $this->assertSame('series-1', $message['data']['key']);
        $this->assertSame('series-1', $message['data']['movie_id']);
    }

    private function message(?string $token, ?string $topic, ?string $image, ?string $key, array $data = []): array
    {
        $method = new ReflectionMethod(FCMNotificationController::class, 'buildMessage');
        $message = $method->invoke(new FCMNotificationController, $token, $topic, 'New movie', 'Streaming now', $image, $key, $data);

        return json_decode(json_encode($message, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_chat_routing_uses_chat_channels_without_inventing_a_movie_id(): void
    {
        foreach (['chat_message' => 'private_chat_messages', 'chat_activity' => 'private_chat_messages', 'chat_invite' => 'chat_invitations'] as $key => $channel) {
            $message = $this->message('device', null, null, $key, ['room_id' => '123']);
            $this->assertSame($channel, $message['android']['notification']['channel_id']);
            $this->assertArrayNotHasKey('movie_id', $message['data']);
            $this->assertSame('3600s', $message['android']['ttl']);
            $this->assertSame('3600', $message['webpush']['headers']['TTL']);
            $this->assertGreaterThanOrEqual(time() + 3599, (int) $message['apns']['headers']['apns-expiration']);
        }
    }
}
