<?php

use App\Models\User;
use App\Models\UserDeviceToken;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    config(['app.key' => 'base64:'.base64_encode(str_repeat('a', 32))]);
    app()->forgetInstance('encrypter');

    Schema::dropIfExists('user_device_tokens');
    Schema::dropIfExists('users');

    Schema::create('users', function (Blueprint $table) {
        $table->id();
    });

    (require database_path('migrations/2026_12_10_000003_create_user_device_tokens_table.php'))->up();
});

afterEach(function () {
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
