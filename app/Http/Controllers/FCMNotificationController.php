<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Notification;

class FCMNotificationController extends Controller
{
    public function send(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => 'nullable|string|max:200',
            'body' => 'nullable|string|max:2000',
            'image' => 'nullable|url|max:2048',
            'token' => 'nullable|string|max:4096',
            'topic' => 'nullable|string|max:900',
            'key' => 'nullable|string|max:255',
            'data' => 'nullable|array',
        ]);

        $result = $this->sendNotification(
            token: $validated['token'] ?? null,
            topic: $validated['topic'] ?? 'all',
            title: $validated['title'] ?? '',
            body: $validated['body'] ?? '',
            image: $validated['image'] ?? null,
            key: $validated['key'] ?? null,
            data: $validated['data'] ?? [],
        );

        return response()->json($result + ['message' => $result['success'] ? 'Notification accepted by FCM.' : 'Notification delivery failed.'], $result['success'] ? 200 : 502);
    }

    public function sendToToken(
        $token,
        $title,
        $body,
        $image = '',
        $key = null,
        array $data = [],
    ): array {
        return $this->sendNotification(
            token: (string) $token,
            topic: null,
            title: (string) $title,
            body: (string) $body,
            image: $image ? (string) $image : null,
            key: $key !== null ? (string) $key : null,
            data: $data,
        );
    }

    public function sendToTopic(
        $topic,
        $title,
        $body,
        $image = '',
        $key = null,
        array $data = [],
    ): array {
        return $this->sendNotification(
            token: null,
            topic: (string) $topic,
            title: (string) $title,
            body: (string) $body,
            image: $image ? (string) $image : null,
            key: $key !== null ? (string) $key : null,
            data: $data,
        );
    }

    private function sendNotification(
        ?string $token,
        ?string $topic,
        string $title,
        string $body,
        ?string $image,
        ?string $key,
        array $data,
    ): array {
        try {
            $credentials = (string) config('firebase.credentials', '');
            if ($credentials === '' || ! is_file($credentials)) {
                throw new \RuntimeException('Firebase credentials are not configured.');
            }

            $message = $this->buildMessage($token, $topic, $title, $body, $image, $key, $data);

            $result = (new Factory)
                ->withServiceAccount($credentials)
                ->createMessaging()
                ->send($message);

            if (($data['type'] ?? null) !== 'smart_engagement') {
                app(\App\Services\Engagement\ExistingPushActivity::class)->record($token);
            }

            return [
                'success' => true,
                'status' => 200,
                'body' => $result,
            ];
        } catch (\Throwable $exception) {
            report($exception);

            return [
                'success' => false,
                'status' => 500,
                'error' => 'Notification delivery failed.',
            ];
        }
    }

    private function buildMessage(
        ?string $token,
        ?string $topic,
        string $title,
        string $body,
        ?string $image,
        ?string $key,
        array $data,
    ): CloudMessage {
        $messageData = [];
        foreach ($data as $dataKey => $dataValue) {
            if (
                $dataValue !== null
                && ! is_array($dataValue)
                && ! is_object($dataValue)
            ) {
                $messageData[(string) $dataKey] = (string) $dataValue;
            }
        }

        if ($key !== null && $key !== '') {
            $messageData['key'] = $key;
        }

        // Keep the legacy key while supplying explicit movie fields to newer apps.
        // Support routing keys are commands, never movie IDs.
        $routingKey = $messageData['key'] ?? '';
        $reserved = ['customer_support', 'chat_message', 'chat_activity', 'chat_invite'];
        if (! in_array($routingKey, $reserved, true) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,190}$/D', $routingKey)) {
            $messageData['movie_id'] = $routingKey;
        } elseif ($routingKey === '' && ! empty($messageData['movie_id'])) {
            $messageData['key'] = $messageData['movie_id'];
        }

        $apns = [
            'headers' => ['apns-priority' => '10'],
            'payload' => [
                'aps' => [
                    'sound' => 'default',
                    'badge' => 1,
                    'content-available' => 1,
                ],
            ],
        ];

        $notification = Notification::create($title, $body);
        if ($image !== null && $image !== '') {
            $notification = $notification->withImageUrl($image);
            $apns['payload']['aps']['mutable-content'] = 1;
            $apns['fcm_options']['image'] = $image;
        }

        $message = CloudMessage::new()
            ->withNotification($notification)
            ->withAndroidConfig([
                'priority' => 'high',
                'notification' => [
                    'channel_id' => match ($routingKey) {
                        'chat_message', 'chat_activity' => 'private_chat_messages',
                        'chat_invite' => 'chat_invitations',
                        default => 'zostream_notifications',
                    },
                    'notification_priority' => 'PRIORITY_HIGH',
                    'sound' => 'default',
                    'color' => '#f45342',
                ],
            ])
            ->withApnsConfig($apns);

        if ($messageData !== []) {
            $message = $message->withData($messageData);
        }

        if (in_array($routingKey, ['chat_message', 'chat_activity', 'chat_invite'], true)) {
            // Match the outbox's lifetime rather than delivering days-old chat
            // alerts when an offline device eventually reconnects.
            $payload = $message->jsonSerialize();
            $payload['android']['ttl'] = '3600s';
            $payload['apns']['headers']['apns-expiration'] = (string) (time() + 3600);
            $payload['webpush']['headers']['TTL'] = '3600';
            $message = CloudMessage::fromArray($payload);
        }

        if (($messageData['type'] ?? null) === 'smart_engagement') {
            // Do not keep an offline phone's reminder queued past tonight's quiet hours.
            $local = now('Asia/Kolkata');
            $expires = $local->copy()->setTime(21, 0);
            $ttl = max(1, min(3600, $expires->timestamp - $local->timestamp));
            $payload = $message->jsonSerialize();
            $payload['android']['ttl'] = $ttl.'s';
            $payload['apns']['headers']['apns-expiration'] = (string) ($local->timestamp + $ttl);
            $payload['webpush']['headers']['TTL'] = (string) $ttl;
            $message = CloudMessage::fromArray($payload);
        }

        return $token !== null && $token !== ''
            ? $message->withToken($token)
            : $message->withTopic($topic ?: 'all');
    }
}
