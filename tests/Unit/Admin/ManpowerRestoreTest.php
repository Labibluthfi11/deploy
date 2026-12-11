<?php

use App\Http\Controllers\Admin\ManpowerController;
use App\Models\EmployeePlacement;
use App\Models\EmployeeWorkAssignment;
use App\Models\Room;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00'));

    Schema::dropIfExists('activity_logs');
    Schema::dropIfExists('employee_shift_overrides');
    Schema::dropIfExists('employee_work_assignments');
    Schema::dropIfExists('employee_room_assignments');
    Schema::dropIfExists('rooms');
    Schema::dropIfExists('users');

    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->string('password');
        $table->string('role')->default('user');
        $table->string('approval_role')->nullable()->unique();
        $table->boolean('is_admin')->default(false);
        $table->boolean('is_active')->default(true);
        $table->date('employment_ended_at')->nullable();
        $table->json('employment_end_snapshot')->nullable();
        $table->timestamps();
    });

    Schema::create('rooms', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('leader_user_id')->nullable();
        $table->timestamps();
    });

    Schema::create('employee_room_assignments', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->unsignedBigInteger('department_id');
        $table->unsignedBigInteger('room_id')->nullable();
        $table->unsignedBigInteger('assigned_by')->nullable();
        $table->timestamp('started_at');
        $table->timestamp('ended_at')->nullable();
        $table->timestamps();
    });

    Schema::create('employee_work_assignments', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->unsignedBigInteger('work_shift_id')->nullable();
        $table->unsignedBigInteger('pay_scheme_id')->nullable();
        $table->date('effective_from');
        $table->date('effective_until')->nullable();
        $table->string('schedule_mode')->nullable();
        $table->string('rotation_group')->nullable();
        $table->timestamps();
    });

    Schema::create('employee_shift_overrides', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->unsignedBigInteger('work_shift_id');
        $table->date('work_date');
        $table->unsignedBigInteger('created_by')->nullable();
        $table->timestamps();
        $table->unique(['user_id', 'work_date']);
    });

    Schema::create('activity_logs', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id')->nullable();
        $table->string('action');
        $table->string('subject')->nullable();
        $table->text('details')->nullable();
        $table->string('ip_address')->nullable();
        $table->timestamps();
    });

    Schema::create('personal_access_tokens', function (Blueprint $table) {
        $table->id();
        $table->morphs('tokenable');
        $table->string('name');
        $table->string('token', 64)->unique();
        $table->text('abilities')->nullable();
        $table->timestamp('last_used_at')->nullable();
        $table->timestamp('expires_at')->nullable();
        $table->timestamps();
    });
});

afterEach(function () {
    Carbon::setTestNow();
    Schema::dropIfExists('activity_logs');
    Schema::dropIfExists('personal_access_tokens');
    Schema::dropIfExists('employee_shift_overrides');
    Schema::dropIfExists('employee_work_assignments');
    Schema::dropIfExists('employee_room_assignments');
    Schema::dropIfExists('rooms');
    Schema::dropIfExists('users');
});

it('revokes an employee approval assignment when employment ends', function () {
    $admin = User::create([
        'name' => 'Approval End Admin',
        'email' => 'approval-end-admin@example.com',
        'password' => 'password',
        'role' => 'super_admin',
    ]);
    $employee = User::create([
        'name' => 'Approval End Employee',
        'email' => 'approval-end-employee@example.com',
        'password' => 'password',
        'role' => 'user',
        'approval_role' => 'supervisor',
        'is_active' => true,
    ]);

    $this->actingAs($admin);
    $request = Request::create('/admin/manpower/employees/' . $employee->id . '/end-employment', 'PUT', [
        'employment_ended_at' => '2026-12-10',
    ]);
    $request->setUserResolver(fn () => $admin);

    $response = app(ManpowerController::class)->endEmployment($request, $employee);

    expect($response->getStatusCode())->toBe(302)
        ->and($employee->fresh()->is_active)->toBeFalse()
        ->and($employee->fresh()->approval_role)->toBeNull();
});

it('restores a mistakenly ended employee and the unchanged operational state', function () {
    $admin = User::create([
        'name' => 'Restore Admin',
        'email' => 'restore-admin@example.com',
        'password' => 'password',
        'role' => 'super_admin',
    ]);
    $employee = User::create([
        'name' => 'Restore Employee',
        'email' => 'restore-employee@example.com',
        'password' => 'password',
        'role' => 'user',
        'is_active' => false,
        'employment_ended_at' => '2026-12-10',
    ]);
    $room = Room::create(['leader_user_id' => null]);
    $placement = EmployeePlacement::create([
        'user_id' => $employee->id,
        'department_id' => 1,
        'room_id' => $room->id,
        'assigned_by' => $admin->id,
        'started_at' => '2026-12-01 09:00:00',
        'ended_at' => '2026-12-10 23:59:59',
    ]);
    $workAssignment = EmployeeWorkAssignment::create([
        'user_id' => $employee->id,
        'work_shift_id' => 1,
        'pay_scheme_id' => 1,
        'effective_from' => '2026-12-01',
        'effective_until' => '2026-12-10',
    ]);
    $override = [
        'user_id' => $employee->id,
        'work_shift_id' => 2,
        'work_date' => '2026-12-12',
        'created_by' => $admin->id,
        'created_at' => '2026-12-09 09:00:00',
        'updated_at' => '2026-12-09 09:00:00',
    ];
    $employee->update([
        'employment_end_snapshot' => [
            'is_active' => true,
            'employment_ended_at' => null,
            'ended_at' => '2026-12-10',
            'placements' => [['id' => $placement->id, 'ended_at' => null]],
            'work_assignments' => [['id' => $workAssignment->id, 'effective_until' => null]],
            'room_leaders' => [['id' => $room->id, 'leader_user_id' => $employee->id]],
            'shift_overrides' => [$override],
        ],
    ]);

    $room->update(['leader_user_id' => null]);
    $this->actingAs($admin);
    $request = Request::create('/admin/manpower/employees/' . $employee->id . '/restore-employment', 'PUT');
    $request->setUserResolver(fn () => $admin);

    $response = app(ManpowerController::class)->restoreEmployment($request, $employee);

    expect($response->getStatusCode())->toBe(302)
        ->and($employee->fresh()->is_active)->toBeTrue()
        ->and($employee->fresh()->employment_ended_at)->toBeNull()
        ->and($employee->fresh()->employment_end_snapshot)->toBeNull()
        ->and($placement->fresh()->ended_at)->toBeNull()
        ->and($workAssignment->fresh()->effective_until)->toBeNull()
        ->and($room->fresh()->leader_user_id)->toBe($employee->id)
        ->and(\Illuminate\Support\Facades\DB::table('employee_shift_overrides')
            ->where('user_id', $employee->id)
            ->whereDate('work_date', '2026-12-12')
            ->exists())->toBeTrue();
});

it('restores a legacy archived account and a recognizable last placement', function () {
    $admin = User::create([
        'name' => 'Legacy Restore Admin',
        'email' => 'legacy-admin@example.com',
        'password' => 'password',
        'role' => 'super_admin',
    ]);
    $employee = User::create([
        'name' => 'Legacy Restore Employee',
        'email' => 'legacy-employee@example.com',
        'password' => 'password',
        'role' => 'user',
        'is_active' => false,
        'employment_ended_at' => '2026-12-10',
    ]);
    $room = Room::create(['leader_user_id' => null]);
    $placement = EmployeePlacement::create([
        'user_id' => $employee->id,
        'department_id' => 1,
        'room_id' => $room->id,
        'assigned_by' => $admin->id,
        'started_at' => '2026-12-01 09:00:00',
        'ended_at' => '2026-12-10 23:59:59',
    ]);

    $this->actingAs($admin);
    $request = Request::create('/admin/manpower/employees/' . $employee->id . '/restore-employment', 'PUT');
    $request->setUserResolver(fn () => $admin);

    $response = app(ManpowerController::class)->restoreEmployment($request, $employee);

    expect($response->getStatusCode())->toBe(302)
        ->and($employee->fresh()->is_active)->toBeTrue()
        ->and($employee->fresh()->employment_ended_at)->toBeNull()
        ->and($placement->fresh()->ended_at)->toBeNull();
});
