<?php

use App\Contracts\FirebaseAccessTokenProvider;
use App\Jobs\SendFirebasePushNotification;
use App\Models\Notification;
use App\Models\User;
use App\Models\UserDeviceToken;
use App\Services\Firebase\FirebaseCloudMessagingSender;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    config(['app.key' => 'base64:'.base64_encode(str_repeat('a', 32))]);
    app()->forgetInstance('encrypter');

    Schema::dropIfExists('notifications');
    Schema::dropIfExists('user_device_tokens');
    Schema::dropIfExists('users');

    Schema::create('users', function (Blueprint $table) {
        $table->id();
    });

    (require database_path('migrations/2026_12_10_000003_create_user_device_tokens_table.php'))->up();

    Schema::create('notifications', function (Blueprint $table) {
        $table->id();
        $table->foreignId('user_id')->constrained()->cascadeOnDelete();
        $table->string('title');
        $table->text('message');
        $table->string('type')->nullable();
        $table->string('target_page')->nullable();
        $table->unsignedBigInteger('target_id')->nullable();
        $table->boolean('is_read')->default(false);
        $table->timestamps();
    });
});

afterEach(function () {
    Schema::dropIfExists('notifications');
    Schema::dropIfExists('user_device_tokens');
    Schema::dropIfExists('users');
});

function deviceTokenTestUser(int $id): User
{
    DB::table('users')->insert(['id' => $id]);

    $user = new User();
    $user->id = $id;
    $user->is_active = true;

    return $user;
}

test('authenticated user can register a device token without exposing it in the response', function () {
    $user = deviceTokenTestUser(1);
    $token = 'device-fcm-token-123';
    Sanctum::actingAs($user);

    $this->putJson('/api/v1/device-tokens', [
        'token' => $token,
        'platform' => 'android',
    ])
        ->assertOk()
        ->assertJson([
            'success' => true,
            'message' => 'Token perangkat berhasil disimpan.',
        ])
        ->assertDontSee($token);

    $this->assertDatabaseHas('user_device_tokens', [
        'user_id' => $user->id,
        'token_hash' => hash('sha256', $token),
        'platform' => 'android',
    ]);

    expect(UserDeviceToken::firstOrFail()->token)->toBe($token)
        ->and(DB::table('user_device_tokens')->value('token'))->not->toBe($token);
});

test('registering the same device token again updates its record instead of duplicating it', function () {
    $user = deviceTokenTestUser(1);
    $token = 'device-fcm-token-456';
    Sanctum::actingAs($user);

    $this->putJson('/api/v1/device-tokens', [
        'token' => $token,
        'platform' => 'android',
    ])->assertOk();

    $this->putJson('/api/v1/device-tokens', [
        'token' => $token,
        'platform' => 'ios',
    ])->assertOk();

    expect(UserDeviceToken::where('token_hash', hash('sha256', $token))->count())->toBe(1)
        ->and(UserDeviceToken::where('token_hash', hash('sha256', $token))->firstOrFail()->platform)->toBe('ios');
});

test('user can only remove their own device token', function () {
    $owner = deviceTokenTestUser(1);
    $otherUser = deviceTokenTestUser(2);
    $token = 'device-fcm-token-789';
    Sanctum::actingAs($owner);

    $this->putJson('/api/v1/device-tokens', [
        'token' => $token,
        'platform' => 'android',
    ])->assertOk();

    Sanctum::actingAs($otherUser);
    $this->deleteJson('/api/v1/device-tokens', ['token' => $token])
        ->assertOk();

    $this->assertDatabaseHas('user_device_tokens', [
        'user_id' => $owner->id,
        'token_hash' => hash('sha256', $token),
    ]);

    Sanctum::actingAs($owner);
    $this->deleteJson('/api/v1/device-tokens', ['token' => $token])
        ->assertOk();

    $this->assertDatabaseMissing('user_device_tokens', [
        'user_id' => $owner->id,
        'token_hash' => hash('sha256', $token),
    ]);
});

test('device token endpoints require authentication', function () {
    $this->putJson('/api/v1/device-tokens', [
        'token' => 'device-fcm-token-unauthenticated',
        'platform' => 'android',
    ])->assertUnauthorized();

    $this->deleteJson('/api/v1/device-tokens', [
        'token' => 'device-fcm-token-unauthenticated',
    ])->assertUnauthorized();
});

test('new database notifications queue one push job per registered device', function () {
    Queue::fake();
    config(['services.firebase.enabled' => true]);
    $user = deviceTokenTestUser(1);

    foreach (['device-fcm-token-a', 'device-fcm-token-b'] as $token) {
        UserDeviceToken::create([
            'user_id' => $user->id,
            'token' => $token,
            'token_hash' => hash('sha256', $token),
            'platform' => 'android',
            'last_seen_at' => now(),
        ]);
    }

    $notification = Notification::create([
        'user_id' => $user->id,
        'title' => 'Pengajuan disetujui',
        'message' => 'Pengajuan kamu telah disetujui.',
        'type' => 'leave_approved',
    ]);

    Queue::assertPushed(SendFirebasePushNotification::class, 2);
    Queue::assertPushed(SendFirebasePushNotification::class, function ($job) use ($notification) {
        return $job->notificationId === $notification->id;
    });
});

test('sender posts a notification and data payload to the configured FCM project', function () {
    config(['services.firebase.project_id' => 'absensi-ansel']);
    Http::fake([
        'https://fcm.googleapis.com/*' => Http::response([
            'name' => 'projects/absensi-ansel/messages/test-message',
        ]),
    ]);

    $accessTokenProvider = Mockery::mock(FirebaseAccessTokenProvider::class);
    $accessTokenProvider->shouldReceive('getAccessToken')
        ->once()
        ->andReturn('test-access-token');

    $deviceToken = new UserDeviceToken([
        'user_id' => 1,
        'token' => 'test-device-token',
        'token_hash' => hash('sha256', 'test-device-token'),
        'platform' => 'android',
    ]);
    $deviceToken->id = 10;

    $notification = new Notification([
        'title' => 'Pengajuan disetujui',
        'message' => 'Pengajuan kamu telah disetujui.',
        'type' => 'leave_approved',
        'target_page' => '/notifications',
        'target_id' => 25,
    ]);
    $notification->id = 20;

    (new FirebaseCloudMessagingSender($accessTokenProvider))->send($deviceToken, $notification);

    Http::assertSent(function (ClientRequest $request) {
        $data = $request->data();

        return $request->url() === 'https://fcm.googleapis.com/v1/projects/absensi-ansel/messages:send'
            && $request->hasHeader('Authorization', 'Bearer test-access-token')
            && data_get($data, 'message.token') === 'test-device-token'
            && data_get($data, 'message.notification.title') === 'Pengajuan disetujui'
            && data_get($data, 'message.data.notification_id') === '20'
            && data_get($data, 'message.data.target_id') === '25';
    });
});

test('sender removes a token only when FCM reports it as unregistered', function () {
    config(['services.firebase.project_id' => 'absensi-ansel']);
    Http::fake([
        'https://fcm.googleapis.com/*' => Http::response([
            'error' => [
                'status' => 'NOT_FOUND',
                'details' => [
                    [
                        '@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError',
                        'errorCode' => 'UNREGISTERED',
                    ],
                ],
            ],
        ], 404),
    ]);

    $accessTokenProvider = Mockery::mock(FirebaseAccessTokenProvider::class);
    $accessTokenProvider->shouldReceive('getAccessToken')
        ->once()
        ->andReturn('test-access-token');

    $user = deviceTokenTestUser(1);
    $deviceToken = UserDeviceToken::create([
        'user_id' => $user->id,
        'token' => 'unregistered-device-token',
        'token_hash' => hash('sha256', 'unregistered-device-token'),
        'platform' => 'android',
    ]);
    $notification = new Notification([
        'title' => 'Pengajuan disetujui',
        'message' => 'Pengajuan kamu telah disetujui.',
    ]);
    $notification->id = 30;

    (new FirebaseCloudMessagingSender($accessTokenProvider))->send($deviceToken, $notification);

    $this->assertDatabaseMissing('user_device_tokens', ['id' => $deviceToken->id]);
});

test('firebase test command previews and sends only to the explicitly selected device', function () {
    config([
        'services.firebase.enabled' => false,
        'services.firebase.project_id' => 'absensi-ansel',
    ]);
    Queue::fake();
    Http::fake([
        'https://fcm.googleapis.com/*' => Http::response([
            'name' => 'projects/absensi-ansel/messages/test-message',
        ]),
    ]);

    $user = deviceTokenTestUser(1);
    $selectedToken = UserDeviceToken::create([
        'user_id' => $user->id,
        'token' => 'selected-device-token',
        'token_hash' => hash('sha256', 'selected-device-token'),
        'platform' => 'android',
    ]);
    UserDeviceToken::create([
        'user_id' => $user->id,
        'token' => 'other-device-token',
        'token_hash' => hash('sha256', 'other-device-token'),
        'platform' => 'android',
    ]);

    $accessTokenProvider = Mockery::mock(FirebaseAccessTokenProvider::class);
    $accessTokenProvider->shouldReceive('getAccessToken')
        ->once()
        ->andReturn('test-access-token');
    $this->app->instance(FirebaseAccessTokenProvider::class, $accessTokenProvider);

    $this->artisan('firebase:send-test', ['device_token_id' => $selectedToken->id])
        ->assertSuccessful();

    expect(Notification::query()->count())->toBe(0);
    Http::assertNothingSent();

    $this->artisan('firebase:send-test', [
        'device_token_id' => $selectedToken->id,
        '--send' => true,
    ])->assertSuccessful();

    Http::assertSentCount(1);
    Http::assertSent(function (ClientRequest $request) {
        return data_get($request->data(), 'message.token') === 'selected-device-token'
            && data_get($request->data(), 'message.notification.title') === 'Tes notifikasi Firebase';
    });
    $this->assertDatabaseHas('notifications', [
        'user_id' => $user->id,
        'type' => 'firebase_test',
    ]);
    Queue::assertNothingPushed();
});

test('firebase test command refuses to send while global notifications are enabled', function () {
    config(['services.firebase.enabled' => true]);
    Http::fake();

    $user = deviceTokenTestUser(1);
    $deviceToken = UserDeviceToken::create([
        'user_id' => $user->id,
        'token' => 'device-token-global-enabled',
        'token_hash' => hash('sha256', 'device-token-global-enabled'),
        'platform' => 'android',
    ]);

    $this->artisan('firebase:send-test', [
        'device_token_id' => $deviceToken->id,
        '--send' => true,
    ])->assertFailed();

    expect(Notification::query()->count())->toBe(0);
    Http::assertNothingSent();
});
