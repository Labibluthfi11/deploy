<?php

namespace App\Services\Firebase;

use App\Contracts\FirebaseAccessTokenProvider;
use Google\Auth\Credentials\ServiceAccountCredentials;
use Illuminate\Support\Facades\Cache;
use JsonException;
use RuntimeException;

class GoogleServiceAccountAccessTokenProvider implements FirebaseAccessTokenProvider
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    public function getAccessToken(): string
    {
        $projectId = config('services.firebase.project_id');
        $credentialsPath = config('services.firebase.credentials');

        if (!is_string($projectId) || trim($projectId) === '') {
            throw new RuntimeException('Firebase project ID is not configured.');
        }

        if (!is_string($credentialsPath) || trim($credentialsPath) === '') {
            throw new RuntimeException('Firebase service-account credentials path is not configured.');
        }

        if (!is_file($credentialsPath) || !is_readable($credentialsPath)) {
            throw new RuntimeException('Firebase service-account credential file is missing or unreadable.');
        }

        $credentialJson = file_get_contents($credentialsPath);

        if (!is_string($credentialJson)) {
            throw new RuntimeException('Firebase service-account credential file could not be read.');
        }

        try {
            $credentialData = json_decode($credentialJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Firebase service-account credential file is not valid JSON.', previous: $exception);
        }

        if (!is_array($credentialData)) {
            throw new RuntimeException('Firebase service-account credential file must contain a JSON object.');
        }

        if (($credentialData['project_id'] ?? null) !== $projectId) {
            throw new RuntimeException('Firebase service-account project ID does not match the configured FCM project ID.');
        }

        $cacheKey = 'firebase.fcm.access-token.'.hash('sha256', $projectId.':'.$credentialsPath);

        return Cache::remember($cacheKey, now()->addMinutes(50), function () use ($credentialData): string {
            $authToken = (new ServiceAccountCredentials(self::SCOPE, $credentialData))->fetchAuthToken();
            $accessToken = $authToken['access_token'] ?? null;

            if (!is_string($accessToken) || $accessToken === '') {
                throw new RuntimeException('Google OAuth did not return an access token for Firebase Cloud Messaging.');
            }

            return $accessToken;
        });
    }
}
