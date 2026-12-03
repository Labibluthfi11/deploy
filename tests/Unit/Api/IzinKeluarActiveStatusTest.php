<?php

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    Schema::dropIfExists('izin_keluars');

    Schema::create('izin_keluars', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->string('status_izin');
        $table->timestamps();
    });
});

afterEach(function () {
    Schema::dropIfExists('izin_keluars');
});

it('returns active izin status only for the authenticated user', function () {
    $user = new User();
    $user->id = 42;
    Sanctum::actingAs($user);

    DB::table('izin_keluars')->insert([
        'user_id' => 43,
        'status_izin' => 'berjalan',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->getJson('/api/v1/izin-keluar/active')
        ->assertOk()
        ->assertJsonPath('data.active', false);

    DB::table('izin_keluars')->insert([
        'user_id' => 42,
        'status_izin' => 'berjalan',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->getJson('/api/v1/izin-keluar/active')
        ->assertOk()
        ->assertJsonPath('data.active', true);
});
