<?php

namespace App\Console\Commands;

use App\Models\Notification;
use App\Models\UserDeviceToken;
use App\Services\Firebase\FirebaseCloudMessagingSender;
use Illuminate\Console\Command;

class SendFirebaseTestNotificationCommand extends Command
{
    protected $signature = 'firebase:send-test
        {device_token_id : ID of the single registered device to target}
        {--send : Actually send the test push instead of previewing it}';

    protected $description = 'Send a one-off Firebase push to one registered device';

    public function handle(FirebaseCloudMessagingSender $sender): int
    {
        if (config('services.firebase.enabled')) {
            $this->error('Refusing to send while global Firebase notifications are enabled.');

            return self::FAILURE;
        }

        $deviceToken = UserDeviceToken::query()->find($this->argument('device_token_id'));

        if (! $deviceToken) {
            $this->error('The requested device token was not found.');

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Target: user %d, device token %d (%s).',
            $deviceToken->user_id,
            $deviceToken->id,
            $deviceToken->platform
        ));

        if (! $this->option('send')) {
            $this->warn('Preview only. Add --send to deliver this test push.');

            return self::SUCCESS;
        }

        $notification = Notification::create([
            'user_id' => $deviceToken->user_id,
            'title' => 'Tes notifikasi Firebase',
            'message' => 'Ini notifikasi uji Firebase dari server.',
            'type' => 'firebase_test',
            'target_page' => '/notifications',
        ]);

        $sender->send($deviceToken, $notification);

        if (! $deviceToken->exists) {
            $notification->delete();
            $this->error('FCM rejected this device token; it was removed. Log in to the app again to register a fresh token.');

            return self::FAILURE;
        }

        $this->info('Firebase accepted the test push for the selected device.');

        return self::SUCCESS;
    }
}
