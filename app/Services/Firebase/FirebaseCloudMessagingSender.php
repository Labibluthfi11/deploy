<?php

namespace App\Services\Firebase;

use App\Contracts\FirebaseAccessTokenProvider;
use App\Models\Notification;
use App\Models\UserDeviceToken;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class FirebaseCloudMessagingSender
{
    public function __construct(
        private readonly FirebaseAccessTokenProvider $accessTokenProvider
    ) {}

    public function send(UserDeviceToken $deviceToken, Notification $notification): void
    {
        $projectId = config('services.firebase.project_id');

        if (!is_string($projectId) || trim($projectId) === '') {
            throw new RuntimeException('Firebase project ID is not configured.');
        }

        $data = [
            'notification_id' => (string) $notification->id,
            'type' => (string) ($notification->type ?? ''),
            'target_page' => (string) ($notification->target_page ?? ''),
            'target_id' => (string) ($notification->target_id ?? ''),
        ];

        $response = Http::acceptJson()
            ->asJson()
            ->withToken($this->accessTokenProvider->getAccessToken())
            ->timeout((int) config('services.firebase.timeout', 15))
            ->post(
                'https://fcm.googleapis.com/v1/projects/'.rawurlencode($projectId).'/messages:send',
                [
                    'message' => [
                        'token' => $deviceToken->token,
                        'notification' => [
                            'title' => (string) $notification->title,
                            'body' => (string) $notification->message,
                        ],
                        'data' => $data,
                        'android' => [
                            'priority' => 'HIGH',
                        ],
                    ],
                ]
            );

        if ($response->successful()) {
            return;
        }

        if ($this->isUnregisteredToken($response->json())) {
            $deviceToken->delete();

            Log::info('Removed an unregistered Firebase device token.', [
                'user_device_token_id' => $deviceToken->id,
                'user_id' => $deviceToken->user_id,
            ]);

            return;
        }

        throw new RuntimeException('Firebase Cloud Messaging request failed with HTTP '.$response->status().'.');
    }

    private function isUnregisteredToken(mixed $responseBody): bool
    {
        $details = data_get($responseBody, 'error.details', []);

        if (!is_array($details)) {
            return false;
        }

        foreach ($details as $detail) {
            if (is_array($detail) && ($detail['errorCode'] ?? null) === 'UNREGISTERED') {
                return true;
            }
        }

        return false;
    }
}
