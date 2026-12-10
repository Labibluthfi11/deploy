<?php

namespace App\Jobs;

use App\Models\Notification;
use App\Models\UserDeviceToken;
use App\Services\Firebase\FirebaseCloudMessagingSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendFirebasePushNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public int $timeout = 30;

    public function __construct(
        public readonly int $notificationId,
        public readonly int $deviceTokenId
    ) {}

    public function handle(FirebaseCloudMessagingSender $sender): void
    {
        $notification = Notification::query()->find($this->notificationId);

        if (!$notification) {
            return;
        }

        $deviceToken = UserDeviceToken::query()
            ->whereKey($this->deviceTokenId)
            ->where('user_id', $notification->user_id)
            ->first();

        if (!$deviceToken) {
            return;
        }

        $sender->send($deviceToken, $notification);
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Firebase push delivery failed after retries.', [
            'notification_id' => $this->notificationId,
            'user_device_token_id' => $this->deviceTokenId,
            'exception' => $exception::class,
            'message' => $exception->getMessage(),
        ]);
    }
}
