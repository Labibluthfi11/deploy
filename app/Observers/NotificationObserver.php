<?php

namespace App\Observers;

use App\Jobs\SendFirebasePushNotification;
use App\Models\Notification;
use App\Models\UserDeviceToken;

class NotificationObserver
{
    public function created(Notification $notification): void
    {
        if (!config('services.firebase.enabled')) {
            return;
        }

        $deviceTokenIds = UserDeviceToken::query()
            ->where('user_id', $notification->user_id)
            ->pluck('id');

        foreach ($deviceTokenIds as $deviceTokenId) {
            SendFirebasePushNotification::dispatch($notification->id, (int) $deviceTokenId)
                ->afterCommit();
        }
    }
}
