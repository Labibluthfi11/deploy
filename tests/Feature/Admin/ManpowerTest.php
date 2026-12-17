<?php

use App\Exports\ManpowerSheetExport;
use App\Exports\ManpowerWorkbookExport;
use App\Models\Absensi;
use App\Models\Department;
use App\Models\EmployeePlacement;
use App\Models\EmployeeShiftOverride;
use App\Models\EmployeeWorkAssignment;
use App\Models\PayScheme;
use App\Models\Room;
use App\Models\User;
use App\Models\WorkShift;
use Maatwebsite\Excel\Facades\Excel;

function manpowerUser(array $attributes = []): User
{
    static $sequence = 0;
    $sequence++;

    return User::create(array_merge([
        'name' => 'Manpower User '.$sequence,
        'email' => 'manpower'.$sequence.'@example.com',
        'password' => 'password',
        'id_karyawan' => 'MP-'.$sequence,
        'departemen' => 'Produksi',
        'employment_type' => 'organik',
        'work_location' => 'produksi',
        'role' => 'user',
        'is_active' => true,
    ], $attributes));
}

test('manpower only counts approved attendance for currently assigned employees', function () {
    $department = Department::create(['name' => 'Produksi']);
    $room = Room::create(['department_id' => $department->id, 'name' => 'Ruang A']);
    $admin = manpowerUser(['role' => 'super_admin']);
    $employee = manpowerUser();
    $pendingEmployee = manpowerUser();

    foreach ([$employee, $pendingEmployee] as $assignedEmployee) {
        EmployeePlacement::create([
            'user_id' => $assignedEmployee->id,
            'department_id' => $department->id,
            'room_id' => $room->id,
            'assigned_by' => $admin->id,
            'started_at' => now()->subDay(),
        ]);
    }

    Absensi::create([
        'user_id' => $employee->id,
        'status' => 'hadir',
        'status_approval' => 'approved',
        'check_in_at' => now('Asia/Jakarta'),
    ]);

    Absensi::create([
        'user_id' => $pendingEmployee->id,
        'status' => 'hadir',
        'status_approval' => 'pending',
        'check_in_at' => now('Asia/Jakarta'),
    ]);

    $this->actingAs($admin)
        ->get(route('admin.manpower.index'))
        ->assertOk()
        ->assertSee('Ruang A')
        ->assertSee('2 karyawan · 1 ruangan')
        ->assertSee('1 hadir')
        ->assertSee('Karyawan ditempatkan')
        ->assertSee('Belum tercatat hadir');
});

test('manpower exports a room and all active rooms with current placement and attendance', function () {
    Excel::fake();

    $production = Department::create(['name' => 'Produksi']);
    $office = Department::create(['name' => 'HRGA']);
    Department::create(['name' => 'Riset']);
    $roomA = Room::create(['department_id' => $production->id, 'name' => 'Ruang A']);
    $roomB = Room::create(['department_id' => $office->id, 'name' => 'Ruang B']);
    $admin = manpowerUser(['role' => 'super_admin']);
    $employeeA = manpowerUser(['name' => 'Employee A']);
    $employeeB = manpowerUser(['name' => 'Employee B']);
    $departmentEmployee = manpowerUser(['name' => 'Department Employee']);
    $poolEmployee = manpowerUser(['name' => 'Pool Employee']);

    foreach ([[$employeeA, $roomA], [$employeeB, $roomB]] as [$employee, $room]) {
        EmployeePlacement::create([
            'user_id' => $employee->id,
            'department_id' => $room->department_id,
            'room_id' => $room->id,
            'assigned_by' => $admin->id,
            'started_at' => now()->subDay(),
        ]);
    }

    EmployeePlacement::create([
        'user_id' => $departmentEmployee->id,
        'department_id' => $production->id,
        'room_id' => null,
        'assigned_by' => $admin->id,
        'started_at' => now()->subDay(),
    ]);
    $production->update(['leader_user_id' => $departmentEmployee->id]);

    Absensi::create([
        'user_id' => $employeeA->id,
        'status' => 'hadir',
        'status_approval' => 'approved',
        'check_in_at' => now('Asia/Jakarta'),
    ]);

    $dateSuffix = now('Asia/Jakarta')->format('Ymd');
    $this->actingAs($admin)
        ->get(route('admin.manpower.export.room', $roomA))
        ->assertOk();

    Excel::assertDownloaded(
        "manpower-ruangan-ruang-a-{$dateSuffix}.xlsx",
        fn ($export) => $export instanceof ManpowerSheetExport
            && $export->collection()->all() === [[
                1,
                $employeeA->id_karyawan,
                'Employee A',
                'Organik',
                'Produksi',
                'Department Employee',
                'Ruang A',
                'Belum ditentukan',
                'Hadir',
            ]]
    );

    $this->actingAs($admin)
        ->get(route('admin.manpower.export.all'))
        ->assertOk();

    Excel::assertDownloaded(
        "manpower-semua-departemen-{$dateSuffix}.xlsx",
        function ($export) use ($departmentEmployee, $poolEmployee) {
            if (! $export instanceof ManpowerWorkbookExport) {
                return false;
            }

            [$summary, $details] = $export->sheets();

            return $summary->collection()->all() === [
                ['HRGA', 'Belum ditentukan', 'Ruang B', 'Belum ditentukan', 1, 0, 'Employee B'],
                ['Produksi', 'Department Employee', 'Ruang A', 'Belum ditentukan', 1, 1, 'Employee A'],
                ['Produksi', 'Department Employee', 'Tim departemen', '', 1, 0, 'Department Employee'],
                ['Riset', 'Belum ditentukan', 'Belum ada ruangan aktif', '', 0, 0, 'Belum ada karyawan'],
                ['', 'TOTAL', '', '', 3, 1, ''],
            ]
                && collect($details->collection()->all())->pluck(2)->all() === [
                    'Employee B',
                    'Employee A',
                    'Department Employee',
                ]
                && collect($details->collection()->all())->pluck(5)->all() === [
                    'Belum ditentukan',
                    'Department Employee',
                    'Department Employee',
                ]
                && in_array($departmentEmployee->name, collect($details->collection()->all())->pluck(2)->all(), true)
                && ! in_array($poolEmployee->name, collect($details->collection()->all())->pluck(2)->all(), true);
        }
    );

    $this->actingAs($admin)
        ->get(route('admin.manpower.export.department', $production))
        ->assertOk();

    Excel::assertDownloaded(
        "manpower-departemen-produksi-{$dateSuffix}.xlsx",
        function ($export) {
            if (! $export instanceof ManpowerWorkbookExport) {
                return false;
            }

            [$summary, $details] = $export->sheets();

            return $summary->collection()->all() === [
                ['Produksi', 'Department Employee', 'Ruang A', 'Belum ditentukan', 1, 1, 'Employee A'],
                ['Produksi', 'Department Employee', 'Tim departemen', '', 1, 0, 'Department Employee'],
                ['', 'TOTAL', '', '', 2, 1, ''],
            ]
                && collect($details->collection()->all())->pluck(2)->all() === [
                    'Employee A',
                    'Department Employee',
                ]
                && collect($details->collection()->all())->pluck(5)->all() === [
                    'Department Employee',
                    'Department Employee',
                ]
                && collect($details->collection()->all())->pluck(4)->unique()->all() === ['Produksi'];
        }
    );
});

test('manpower displays leave type and approval status for employees by department', function () {
    $department = Department::create(['name' => 'Produksi']);
    $room = Room::create(['department_id' => $department->id, 'name' => 'Ruang A']);
    $admin = manpowerUser(['role' => 'super_admin']);
    $employees = [
        'pendingIzin' => manpowerUser(),
        'pendingSakit' => manpowerUser(),
        'rejectedSakit' => manpowerUser(),
        'approvedIzin' => manpowerUser(),
    ];

    foreach ($employees as $employee) {
        EmployeePlacement::create([
            'user_id' => $employee->id,
            'department_id' => $department->id,
            'room_id' => $room->id,
            'assigned_by' => $admin->id,
            'started_at' => now()->subDay(),
        ]);
    }

    foreach ([
        ['employee' => $employees['pendingIzin'], 'status' => 'izin', 'approval' => 'pending'],
        ['employee' => $employees['pendingSakit'], 'status' => 'sakit', 'approval' => 'pending'],
        ['employee' => $employees['rejectedSakit'], 'status' => 'sakit', 'approval' => 'rejected'],
        ['employee' => $employees['approvedIzin'], 'status' => 'izin', 'approval' => 'approved'],
    ] as $leave) {
        Absensi::create([
            'user_id' => $leave['employee']->id,
            'status' => $leave['status'],
            'status_approval' => $leave['approval'],
            'check_in_at' => now('Asia/Jakarta'),
        ]);
    }

    $this->actingAs($admin)
        ->get(route('admin.manpower.index'))
        ->assertOk()
        ->assertSee('Izin · Pending')
        ->assertSee('Sakit · Pending')
        ->assertSee('Sakit · Ditolak')
        ->assertSee('Izin')
        ->assertDontSee('Belum terverifikasi');
});

test('moving an employee preserves old room history and keeps one active placement', function () {
    $department = Department::create(['name' => 'Produksi']);
    $roomA = Room::create(['department_id' => $department->id, 'name' => 'Ruang A']);
    $roomB = Room::create(['department_id' => $department->id, 'name' => 'Ruang B']);
    $admin = manpowerUser(['role' => 'super_admin']);
    $employee = manpowerUser();

    $this->actingAs($admin)
        ->put(route('admin.manpower.assignment', $employee), ['destination' => 'room:'.$roomA->id])
        ->assertRedirect();

    $firstAssignment = EmployeePlacement::where('user_id', $employee->id)->firstOrFail();
    expect($firstAssignment->ended_at)->toBeNull();

    $this->actingAs($admin)
        ->put(route('admin.manpower.assignment', $employee), ['destination' => 'room:'.$roomB->id])
        ->assertRedirect();

    $this->actingAs($admin)
        ->put(route('admin.manpower.assignment', $employee), ['destination' => 'department:'.$department->id])
        ->assertRedirect();

    expect(EmployeePlacement::where('user_id', $employee->id)->count())->toBe(3)
        ->and(EmployeePlacement::where('user_id', $employee->id)->whereNull('ended_at')->count())->toBe(1)
        ->and($firstAssignment->fresh()->ended_at)->not->toBeNull()
        ->and($employee->fresh()->currentPlacement->department_id)->toBe($department->id)
        ->and($employee->fresh()->currentPlacement->room_id)->toBeNull();
});

test('ending employment deactivates access and preserves employee history', function () {
    $department = Department::create(['name' => 'Produksi']);
    $room = Room::create(['department_id' => $department->id, 'name' => 'Ruang A']);
    $admin = manpowerUser(['role' => 'super_admin']);
    $employee = manpowerUser();
    $shift = WorkShift::create([
        'name' => 'Employment end shift',
        'starts_at' => '08:00:00',
        'ends_at' => '17:00:00',
    ]);
    $payScheme = PayScheme::create([
        'name' => 'Employment end scheme',
        'daily_salary' => 100000,
    ]);
    $workAssignment = EmployeeWorkAssignment::create([
        'user_id' => $employee->id,
        'work_shift_id' => $shift->id,
        'pay_scheme_id' => $payScheme->id,
        'effective_from' => today()->subDays(2)->toDateString(),
        'schedule_mode' => 'fixed',
    ]);
    $placement = EmployeePlacement::create([
        'user_id' => $employee->id,
        'department_id' => $department->id,
        'room_id' => $room->id,
        'assigned_by' => $admin->id,
        'started_at' => now()->subDay(),
    ]);
    $room->update(['leader_user_id' => $employee->id]);
    $department->update(['leader_user_id' => $employee->id]);
    $attendance = Absensi::create([
        'user_id' => $employee->id,
        'status' => 'hadir',
        'status_approval' => 'approved',
        'check_in_at' => now()->subDay(),
    ]);
    EmployeeShiftOverride::create([
        'user_id' => $employee->id,
        'work_shift_id' => $shift->id,
        'work_date' => today()->addDay()->toDateString(),
        'created_by' => $admin->id,
    ]);
    $plainToken = $employee->createToken('mobile')->plainTextToken;
    $endDate = today()->toDateString();

    $this->actingAs($admin)
        ->put(route('admin.manpower.employees.end-employment', $employee), [
            'employment_ended_at' => today()->addDay()->toDateString(),
        ])
        ->assertSessionHasErrors('employment_ended_at');

    expect($employee->fresh()->is_active)->toBeTrue();

    $this->actingAs($admin)
        ->put(route('admin.manpower.employees.end-employment', $employee), [
            'employment_ended_at' => $endDate,
        ])
        ->assertRedirect()
        ->assertSessionHas('status');

    expect($employee->fresh()->is_active)->toBeFalse()
        ->and($employee->fresh()->employment_ended_at->toDateString())->toBe($endDate)
        ->and($employee->fresh()->employment_end_snapshot)->toBeArray()
        ->and($placement->fresh()->ended_at)->not->toBeNull()
        ->and($workAssignment->fresh()->effective_until->toDateString())->toBe($endDate)
        ->and($room->fresh()->leader_user_id)->toBeNull()
        ->and($department->fresh()->leader_user_id)->toBeNull()
        ->and(EmployeeShiftOverride::where('user_id', $employee->id)->exists())->toBeFalse()
        ->and($employee->tokens()->count())->toBe(0)
        ->and($attendance->fresh())->not->toBeNull();

    $this->withToken($plainToken)
        ->getJson('/api/v1/user')
        ->assertUnauthorized();

    $this->postJson('/api/v1/login', [
        'email' => $employee->email,
        'password' => 'password',
    ])->assertUnauthorized();

    $this->actingAs($admin)
        ->get(route('admin.manpower.index'))
        ->assertOk()
        ->assertSee('Arsip karyawan keluar')
        ->assertSee($employee->name)
        ->assertSee(route('admin.absensi.user', $employee), false)
        ->assertSee('Detail');

    $this->actingAs($admin)
        ->put(route('admin.manpower.employees.restore-employment', $employee))
        ->assertRedirect()
        ->assertSessionHas('status');

    expect($employee->fresh()->is_active)->toBeTrue()
        ->and($employee->fresh()->employment_ended_at)->toBeNull()
        ->and($employee->fresh()->employment_end_snapshot)->toBeNull()
        ->and($placement->fresh()->ended_at)->toBeNull()
        ->and($workAssignment->fresh()->effective_until)->toBeNull()
        ->and($room->fresh()->leader_user_id)->toBe($employee->id)
        ->and($department->fresh()->leader_user_id)->toBe($employee->id)
        ->and(EmployeeShiftOverride::where('user_id', $employee->id)->whereDate('work_date', today()->addDay())->exists())->toBeTrue()
        ->and($employee->tokens()->count())->toBe(0);
});

test('restoring employment does not overwrite assignments changed after ending employment', function () {
    $department = Department::create(['name' => 'Restore Conflict']);
    $room = Room::create(['department_id' => $department->id, 'name' => 'Restore Room']);
    $admin = manpowerUser(['role' => 'super_admin']);
    $employee = manpowerUser();
    $newLeader = manpowerUser();
    $oldPlacement = EmployeePlacement::create([
        'user_id' => $employee->id,
        'department_id' => $department->id,
        'room_id' => $room->id,
        'assigned_by' => $admin->id,
        'started_at' => now()->subDay(),
    ]);
    $room->update(['leader_user_id' => $employee->id]);

    $this->actingAs($admin)
        ->put(route('admin.manpower.employees.end-employment', $employee), [
            'employment_ended_at' => today()->toDateString(),
        ])
        ->assertRedirect();

    $room->update(['leader_user_id' => $newLeader->id]);

    $this->actingAs($admin)
        ->put(route('admin.manpower.employees.restore-employment', $employee))
        ->assertSessionHasErrors('restore');

    expect($employee->fresh()->is_active)->toBeFalse()
        ->and($oldPlacement->fresh()->ended_at)->not->toBeNull()
        ->and($room->fresh()->leader_user_id)->toBe($newLeader->id)
        ->and($employee->fresh()->employment_end_snapshot)->toBeArray();
});

test('restoring employment does not overwrite a changed department leader', function () {
    $department = Department::create(['name' => 'Department Leader Conflict']);
    $admin = manpowerUser(['role' => 'super_admin']);
    $employee = manpowerUser(['name' => 'Former Department Leader']);
    $replacementLeader = manpowerUser(['name' => 'Replacement Department Leader']);

    EmployeePlacement::create([
        'user_id' => $employee->id,
        'department_id' => $department->id,
        'room_id' => null,
        'assigned_by' => $admin->id,
        'started_at' => now()->subDay(),
    ]);
    $department->update(['leader_user_id' => $employee->id]);

    $this->actingAs($admin)
        ->put(route('admin.manpower.employees.end-employment', $employee), [
            'employment_ended_at' => today()->toDateString(),
        ])
        ->assertRedirect();

    $department->update(['leader_user_id' => $replacementLeader->id]);

    $this->actingAs($admin)
        ->put(route('admin.manpower.employees.restore-employment', $employee))
        ->assertSessionHasErrors('restore');

    expect($employee->fresh()->is_active)->toBeFalse()
        ->and($department->fresh()->leader_user_id)->toBe($replacementLeader->id);
});

test('restores legacy archived employee and latest placement when it is safe', function () {
    $admin = manpowerUser(['role' => 'super_admin']);
    $department = Department::create(['name' => 'Legacy Restore']);
    $room = Room::create(['department_id' => $department->id, 'name' => 'Legacy Room']);
    $employee = manpowerUser([
        'is_active' => false,
        'employment_ended_at' => today()->subDay()->toDateString(),
    ]);
    $placement = EmployeePlacement::create([
        'user_id' => $employee->id,
        'department_id' => $department->id,
        'room_id' => $room->id,
        'assigned_by' => $admin->id,
        'started_at' => today()->subDays(10)->startOfDay(),
        'ended_at' => today()->subDay()->endOfDay(),
    ]);

    $this->actingAs($admin)
        ->put(route('admin.manpower.employees.restore-employment', $employee))
        ->assertRedirect()
        ->assertSessionHas('status');

    expect($employee->fresh()->is_active)->toBeTrue()
        ->and($employee->fresh()->employment_ended_at)->toBeNull()
        ->and($placement->fresh()->ended_at)->toBeNull();
});

test('active employee dashboards and recap lists exclude archived users', function () {
    $admin = manpowerUser(['role' => 'super_admin']);
    $activeEmployee = manpowerUser(['name' => 'Active Employee']);
    $inactiveEmployee = manpowerUser([
        'name' => 'Archived Employee',
        'is_active' => false,
        'employment_ended_at' => today()->subDay()->toDateString(),
    ]);

    $this->actingAs($admin)
        ->get(route('admin.absensi.index'))
        ->assertOk()
        ->assertSee($activeEmployee->name)
        ->assertDontSee($inactiveEmployee->name);

    $this->actingAs($admin)
        ->get(route('admin.absensi.recap'))
        ->assertOk()
        ->assertSee($activeEmployee->name)
        ->assertDontSee($inactiveEmployee->name);
});

test('department-only placements are counted without requiring a room', function () {
    $department = Department::create(['name' => 'IT']);
    $admin = manpowerUser(['role' => 'super_admin']);
    $employee = manpowerUser();

    $this->actingAs($admin)
        ->put(route('admin.manpower.assignment', $employee), ['destination' => 'department:'.$department->id])
        ->assertRedirect();

    $this->actingAs($admin)
        ->get(route('admin.manpower.index'))
        ->assertOk()
        ->assertSee('Tim departemen')
        ->assertSee('1 orang')
        ->assertSee('IT · Langsung di departemen');
});

test('room leaders must be assigned employees and are cleared when moved out', function () {
    $department = Department::create(['name' => 'Produksi']);
    $room = Room::create(['department_id' => $department->id, 'name' => 'Ruang A']);
    $admin = manpowerUser(['role' => 'super_admin']);
    $leader = manpowerUser();
    $unassignedEmployee = manpowerUser();

    $this->actingAs($admin)
        ->put(route('admin.manpower.assignment', $leader), ['destination' => 'room:'.$room->id])
        ->assertRedirect();

    $this->put(route('admin.manpower.rooms.leader.update', $room), [
        'leader_user_id' => $unassignedEmployee->id,
    ])->assertSessionHasErrors('leader_user_id');

    $this->put(route('admin.manpower.rooms.leader.update', $room), [
        'leader_user_id' => $leader->id,
    ])->assertRedirect();

    expect($room->fresh()->leader_user_id)->toBe($leader->id);

    $this->put(route('admin.manpower.assignment', $leader), ['destination' => 'pool'])
        ->assertRedirect();

    expect($room->fresh()->leader_user_id)->toBeNull();
});

test('department leaders must be active employees in the department and clear when moved out', function () {
    $department = Department::create(['name' => 'Produksi']);
    $otherDepartment = Department::create(['name' => 'HRGA']);
    $admin = manpowerUser(['role' => 'super_admin']);
    $leader = manpowerUser(['name' => 'Department Leader']);
    $employeeInOtherDepartment = manpowerUser(['name' => 'Other Department Employee']);
    $inactiveEmployee = manpowerUser(['name' => 'Inactive Department Employee', 'is_active' => false]);

    $this->actingAs($admin)
        ->put(route('admin.manpower.assignment', $leader), ['destination' => 'department:'.$department->id])
        ->assertRedirect();
    $this->actingAs($admin)
        ->put(route('admin.manpower.assignment', $employeeInOtherDepartment), ['destination' => 'department:'.$otherDepartment->id])
        ->assertRedirect();
    EmployeePlacement::create([
        'user_id' => $inactiveEmployee->id,
        'department_id' => $department->id,
        'room_id' => null,
        'assigned_by' => $admin->id,
        'started_at' => now()->subDay(),
    ]);

    $this->put(route('admin.manpower.departments.leader.update', $department), [
        'leader_user_id' => $employeeInOtherDepartment->id,
    ])->assertSessionHasErrors('leader_user_id');
    $this->put(route('admin.manpower.departments.leader.update', $department), [
        'leader_user_id' => $inactiveEmployee->id,
    ])->assertSessionHasErrors('leader_user_id');

    $this->put(route('admin.manpower.departments.leader.update', $department), [
        'leader_user_id' => $leader->id,
    ])->assertRedirect();

    expect($department->fresh()->leader_user_id)->toBe($leader->id);
    $this->actingAs($admin)
        ->get(route('admin.manpower.index'))
        ->assertOk()
        ->assertSee('Leader: Department Leader');

    $this->actingAs($admin)
        ->put(route('admin.manpower.assignment', $leader), ['destination' => 'department:'.$otherDepartment->id])
        ->assertRedirect();

    expect($department->fresh()->leader_user_id)->toBeNull();
});

test('deleting a room removes its placement history and returns assigned employees to the pool', function () {
    $department = Department::create(['name' => 'Produksi']);
    $room = Room::create(['department_id' => $department->id, 'name' => 'Ruang A']);
    $admin = manpowerUser(['role' => 'super_admin']);
    $employee = manpowerUser();

    EmployeePlacement::create([
        'user_id' => $employee->id,
        'department_id' => $department->id,
        'room_id' => $room->id,
        'assigned_by' => $admin->id,
        'started_at' => now()->subDay(),
        'ended_at' => now(),
    ]);
    EmployeePlacement::create([
        'user_id' => $employee->id,
        'department_id' => $department->id,
        'room_id' => $room->id,
        'assigned_by' => $admin->id,
        'started_at' => now(),
    ]);
    $department->update(['leader_user_id' => $employee->id]);

    $this->actingAs($admin)
        ->delete(route('admin.manpower.rooms.destroy', $room))
        ->assertRedirect();

    expect(Room::find($room->id))->toBeNull()
        ->and($department->fresh()->leader_user_id)->toBeNull()
        ->and(EmployeePlacement::where('user_id', $employee->id)->exists())->toBeFalse()
        ->and($employee->fresh()->currentPlacement)->toBeNull()
        ->and($employee->fresh()->departemen)->toBe('Produksi');
});

test('deleting a department removes its history and preserves employees active elsewhere', function () {
    $department = Department::create(['name' => 'IT']);
    $room = Room::create(['department_id' => $department->id, 'name' => 'Ruang IT']);
    $otherDepartment = Department::create(['name' => 'HRGA']);
    $admin = manpowerUser(['role' => 'super_admin']);
    $employee = manpowerUser(['departemen' => 'IT']);
    $movedEmployee = manpowerUser(['departemen' => 'HRGA']);

    EmployeePlacement::create([
        'user_id' => $employee->id,
        'department_id' => $department->id,
        'room_id' => $room->id,
        'assigned_by' => $admin->id,
        'started_at' => now(),
    ]);
    EmployeePlacement::create([
        'user_id' => $movedEmployee->id,
        'department_id' => $department->id,
        'room_id' => $room->id,
        'assigned_by' => $admin->id,
        'started_at' => now()->subDays(2),
        'ended_at' => now()->subDay(),
    ]);
    EmployeePlacement::create([
        'user_id' => $movedEmployee->id,
        'department_id' => $otherDepartment->id,
        'room_id' => null,
        'assigned_by' => $admin->id,
        'started_at' => now()->subDay(),
    ]);

    $this->actingAs($admin)
        ->delete(route('admin.manpower.departments.destroy', $department))
        ->assertRedirect();

    expect(Department::find($department->id))->toBeNull()
        ->and(Room::find($room->id))->toBeNull()
        ->and(EmployeePlacement::where('user_id', $employee->id)->exists())->toBeFalse()
        ->and($employee->fresh()->departemen)->toBeNull()
        ->and(EmployeePlacement::where('user_id', $movedEmployee->id)->count())->toBe(1)
        ->and($movedEmployee->fresh()->departemen)->toBe('HRGA')
        ->and($movedEmployee->fresh())->not->toBeNull();
});

test('registration departments endpoint only returns active department options', function () {
    Department::create(['name' => 'Produksi']);

    $this->getJson('/api/v1/departments')
        ->assertOk()
        ->assertJsonPath('data.0.name', 'Produksi');
});

test('employee registration rejects departments that are not configured', function () {
    $this->postJson('/api/v1/register', [
        'name' => 'New Employee',
        'email' => 'new.employee@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
        'id_karyawan' => 'MP-NEW-1',
        'departemen' => 'Unconfigured Department',
        'employment_type' => 'organik',
        'work_location' => 'produksi',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('departemen');
});
