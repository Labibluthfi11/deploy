<?php

use App\Http\Controllers\Admin\ApprovalAssignmentController;
use App\Models\Absensi;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    config(['services.firebase.enabled' => false]);
    Schema::dropIfExists('notifications');
    Schema::dropIfExists('izin_keluars');
    Schema::dropIfExists('scheduled_lemburs');
    Schema::dropIfExists('absensis');
    Schema::dropIfExists('activity_logs');
    Schema::dropIfExists('users');

    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->string('password')->nullable();
        $table->string('role')->default('user');
        $table->string('approval_role')->nullable()->unique();
        $table->boolean('is_active')->default(true);
        $table->boolean('is_admin')->default(false);
        $table->string('work_location')->nullable();
        $table->string('id_karyawan')->nullable();
        $table->string('employment_type')->nullable();
        $table->timestamps();
    });

    Schema::create('notifications', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->string('title');
        $table->text('message');
        $table->string('type')->nullable();
        $table->string('target_page')->nullable();
        $table->unsignedBigInteger('target_id')->nullable();
        $table->boolean('is_read')->default(false);
        $table->timestamps();
    });

    Schema::create('absensis', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->unsignedBigInteger('parent_id')->nullable();
        $table->string('status')->nullable();
        $table->string('tipe')->nullable();
        $table->string('submission_type')->nullable();
        $table->string('status_approval')->nullable();
        $table->unsignedTinyInteger('current_approval_level')->default(1);
        $table->string('rejected_by')->nullable();
        $table->timestamp('rejected_at')->nullable();
        $table->timestamp('approved_at')->nullable();
        $table->text('catatan_admin')->nullable();
        $table->text('keterangan_izin_sakit')->nullable();
        $table->text('lembur_keterangan')->nullable();
        $table->text('keterangan_goals')->nullable();
        $table->string('file_bukti')->nullable();
        $table->string('foto_pulang')->nullable();
        $table->string('foto_pulang_2')->nullable();
        $table->string('foto_pulang_3')->nullable();
        $table->string('foto_pulang_4')->nullable();
        $table->string('foto_pulang_5')->nullable();
        $table->string('foto_pulang_6')->nullable();
        $table->timestamp('check_in_at')->nullable();
        $table->timestamp('check_out_at')->nullable();
        $table->date('end_date')->nullable();
        $table->unsignedSmallInteger('total_days')->nullable();
        $table->string('jam_pulang_rencana')->nullable();
        $table->timestamp('lembur_start')->nullable();
        $table->timestamp('lembur_end')->nullable();
        $table->json('workflow_status')->nullable();
        $table->json('payroll_snapshot')->nullable();
        $table->decimal('base_salary', 12, 2)->nullable();
        $table->decimal('late_penalty', 12, 2)->nullable();
        $table->decimal('final_salary', 12, 2)->nullable();
        $table->integer('overtime_minutes')->nullable();
        $table->decimal('overtime_pay', 12, 2)->nullable();
        $table->timestamps();
    });

    Schema::create('scheduled_lemburs', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->date('tanggal_lembur')->nullable();
        $table->string('keterangan')->nullable();
        $table->string('foto_bukti')->nullable();
        $table->string('status')->nullable();
        $table->unsignedTinyInteger('current_approval_level')->default(1);
        $table->timestamps();
    });

    Schema::create('izin_keluars', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->string('tipe_izin')->nullable();
        $table->string('foto_surat')->nullable();
        $table->text('alasan_keluar')->nullable();
        $table->timestamp('waktu_keluar')->nullable();
        $table->timestamp('waktu_kembali')->nullable();
        $table->string('status_izin')->nullable();
        $table->string('status_approval')->nullable();
        $table->unsignedTinyInteger('current_approval_level')->default(1);
        $table->timestamps();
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
});

afterEach(function () {
    Schema::dropIfExists('notifications');
    Schema::dropIfExists('izin_keluars');
    Schema::dropIfExists('scheduled_lemburs');
    Schema::dropIfExists('absensis');
    Schema::dropIfExists('activity_logs');
    Schema::dropIfExists('users');
});

function mobileApprovalUser(int $id, string $location, ?string $approvalRole = null, string $role = 'user'): User
{
    DB::table('users')->insert([
        'id' => $id,
        'name' => "Approval User {$id}",
        'email' => "approval{$id}@example.com",
        'password' => 'password',
        'role' => $role,
        'approval_role' => $approvalRole,
        'is_active' => true,
        'is_admin' => false,
        'work_location' => $location,
        'id_karyawan' => "EMP-{$id}",
        'employment_type' => 'organik',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return User::query()->findOrFail($id);
}

function mobileApprovalAbsensi(int $userId, int $level, string $type = 'izin'): Absensi
{
    return Absensi::query()->create([
        'user_id' => $userId,
        'status' => $type,
        'tipe' => $type,
        'submission_type' => $type,
        'status_approval' => 'pending',
        'current_approval_level' => $level,
        'check_in_at' => now(),
        'payroll_snapshot' => ['payroll_enabled' => false],
    ]);
}

function mobileWeekendAttendance(int $userId, string $checkInAt, string $approvalStatus = 'pending'): Absensi
{
    return Absensi::query()->create([
        'user_id' => $userId,
        'status' => 'hadir',
        'tipe' => null,
        'submission_type' => null,
        'status_approval' => $approvalStatus,
        'current_approval_level' => 1,
        'check_in_at' => $checkInAt,
        'payroll_snapshot' => ['payroll_enabled' => false],
    ]);
}

test('mobile approval list is limited to the assigned stage and excludes own submissions', function () {
    $supervisor = mobileApprovalUser(1, 'produksi', 'supervisor');
    $productionEmployee = mobileApprovalUser(2, 'produksi');
    $officeEmployee = mobileApprovalUser(3, 'office');

    $supervisorItem = mobileApprovalAbsensi($productionEmployee->id, 1);
    mobileApprovalAbsensi($productionEmployee->id, 2);
    mobileApprovalAbsensi($officeEmployee->id, 1);
    mobileApprovalAbsensi($supervisor->id, 1);
    DB::table('scheduled_lemburs')->insert([
        'user_id' => $productionEmployee->id,
        'tanggal_lembur' => today()->toDateString(),
        'status' => 'pending',
        'current_approval_level' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('izin_keluars')->insert([
        'user_id' => $productionEmployee->id,
        'status_izin' => 'selesai',
        'status_approval' => 'pending',
        'current_approval_level' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Sanctum::actingAs($supervisor);

    $this->getJson('/api/v1/approvals')
        ->assertOk()
        ->assertJsonPath('approval_role', 'supervisor')
        ->assertJsonCount(3, 'items')
        ->assertJsonFragment(['kind' => 'absensi', 'id' => $supervisorItem->id])
        ->assertJsonFragment(['kind' => 'scheduled-lembur'])
        ->assertJsonFragment(['kind' => 'izin-keluar']);
});

test('new attendance request notifies only the approver assigned to its current stage', function () {
    $supervisor = mobileApprovalUser(1, 'produksi', 'supervisor');
    $manager = mobileApprovalUser(2, 'produksi', 'manager');
    $employee = mobileApprovalUser(3, 'produksi');

    $request = mobileApprovalAbsensi($employee->id, 1, 'sakit');

    $this->assertDatabaseHas('notifications', [
        'user_id' => $supervisor->id,
        'type' => 'approval_request_received',
        'target_page' => '/approvals',
        'target_id' => $request->id,
    ]);
    $this->assertDatabaseMissing('notifications', [
        'user_id' => $manager->id,
        'target_id' => $request->id,
    ]);
    $this->assertDatabaseMissing('notifications', [
        'user_id' => $employee->id,
        'target_id' => $request->id,
    ]);
});

test('approval progression notifies the next assigned approver', function () {
    $supervisor = mobileApprovalUser(1, 'produksi', 'supervisor');
    $manager = mobileApprovalUser(2, 'produksi', 'manager');
    $employee = mobileApprovalUser(3, 'produksi');
    $request = mobileApprovalAbsensi($employee->id, 1, 'lembur');

    $request->update(['current_approval_level' => 2]);

    $this->assertDatabaseHas('notifications', [
        'user_id' => $supervisor->id,
        'target_id' => $request->id,
    ]);
    $this->assertDatabaseHas('notifications', [
        'user_id' => $manager->id,
        'target_id' => $request->id,
    ]);
    expect(DB::table('notifications')->where('target_id', $request->id)->count())->toBe(2);
});

test('scheduled overtime and completed exit-permit requests notify their current approver', function () {
    $manager = mobileApprovalUser(1, 'office', 'manager');
    $employee = mobileApprovalUser(2, 'office');

    $scheduledOvertime = \App\Models\ScheduledLembur::query()->create([
        'user_id' => $employee->id,
        'tanggal_lembur' => today(),
        'keterangan' => 'Pekerjaan mendesak',
        'status' => 'pending',
        'current_approval_level' => 1,
    ]);
    $exitPermit = \App\Models\IzinKeluar::query()->create([
        'user_id' => $employee->id,
        'status_izin' => 'berjalan',
        'status_approval' => 'pending',
        'current_approval_level' => 1,
    ]);

    $exitPermit->update(['status_izin' => 'selesai']);

    $this->assertDatabaseHas('notifications', [
        'user_id' => $manager->id,
        'type' => 'approval_request_received',
        'target_page' => '/approvals',
        'target_id' => $scheduledOvertime->id,
    ]);
    $this->assertDatabaseHas('notifications', [
        'user_id' => $manager->id,
        'type' => 'approval_request_received',
        'target_page' => '/approvals',
        'target_id' => $exitPermit->id,
    ]);
});

test('manager sees only production level two and office level one approvals', function () {
    $manager = mobileApprovalUser(1, 'office', 'manager');
    $productionEmployee = mobileApprovalUser(2, 'produksi');
    $officeEmployee = mobileApprovalUser(3, 'office');

    $productionManagerItem = mobileApprovalAbsensi($productionEmployee->id, 2);
    $officeManagerItem = mobileApprovalAbsensi($officeEmployee->id, 1);
    mobileApprovalAbsensi($productionEmployee->id, 1);
    mobileApprovalAbsensi($officeEmployee->id, 2);

    Sanctum::actingAs($manager);

    $this->getJson('/api/v1/approvals')
        ->assertOk()
        ->assertJsonCount(2, 'items')
        ->assertJsonFragment(['id' => $productionManagerItem->id])
        ->assertJsonFragment(['id' => $officeManagerItem->id]);
});

test('mobile approval endpoints deny accounts without an assignment and reject wrong-stage actions', function () {
    $employee = mobileApprovalUser(1, 'produksi');
    $supervisor = mobileApprovalUser(2, 'produksi', 'supervisor');
    $productionEmployee = mobileApprovalUser(3, 'produksi');
    $wrongStage = mobileApprovalAbsensi($productionEmployee->id, 2);
    $ownSubmission = mobileApprovalAbsensi($supervisor->id, 1);
    $validStage = mobileApprovalAbsensi($productionEmployee->id, 1);

    Sanctum::actingAs($employee);
    $this->getJson('/api/v1/approvals')->assertForbidden();

    Sanctum::actingAs($supervisor);
    $this->postJson("/api/v1/approvals/absensi/{$wrongStage->id}/approve")
        ->assertForbidden();
    $this->postJson("/api/v1/approvals/absensi/{$ownSubmission->id}/approve")
        ->assertForbidden();
    $this->postJson("/api/v1/approvals/absensi/{$validStage->id}/reject")
        ->assertStatus(422)
        ->assertJsonValidationErrors('catatan_admin');
});

test('mobile approval action advances the same workflow used by the web approval page', function () {
    $supervisor = mobileApprovalUser(1, 'produksi', 'supervisor');
    $employee = mobileApprovalUser(2, 'produksi');
    $record = mobileApprovalAbsensi($employee->id, 1);

    Sanctum::actingAs($supervisor);

    $this->postJson("/api/v1/approvals/absensi/{$record->id}/approve")
        ->assertOk()
        ->assertJsonPath('status', 'success');

    expect($record->fresh()->current_approval_level)->toBe(2)
        ->and($record->fresh()->status_approval)->toBe('pending')
        ->and($record->fresh()->workflow_status['supervisor'])->toBe('approved');
});

test('rejecting an overtime attendance request includes its Indonesian overtime date and reason', function () {
    $manager = mobileApprovalUser(1, 'office', 'manager');
    $employee = mobileApprovalUser(2, 'office');
    $record = mobileApprovalAbsensi($employee->id, 1, 'lembur');
    $record->forceFill([
        'lembur_start' => '2026-12-15 18:00:00',
        'base_salary' => 0,
        'late_penalty' => 0,
    ])->save();

    Sanctum::actingAs($manager);

    $this->postJson("/api/v1/approvals/absensi/{$record->id}/reject", [
        'catatan_admin' => 'jam lembur perbaiki',
    ])->assertOk();

    expect(DB::table('notifications')
        ->where('user_id', $employee->id)
        ->where('target_id', $record->id)
        ->value('message'))
        ->toBe('Pengajuan lembur tanggal 15 Desember 2026 ditolak oleh Manager. Alasan: jam lembur perbaiki');
});

test('rejecting a non-overtime attendance request keeps its existing notification message', function () {
    $manager = mobileApprovalUser(1, 'office', 'manager');
    $employee = mobileApprovalUser(2, 'office');
    $record = mobileApprovalAbsensi($employee->id, 1, 'sakit');
    $record->forceFill(['base_salary' => 0, 'late_penalty' => 0])->save();

    Sanctum::actingAs($manager);

    $this->postJson("/api/v1/approvals/absensi/{$record->id}/reject", [
        'catatan_admin' => 'Mohon lengkapi bukti.',
    ])->assertOk();

    expect(DB::table('notifications')
        ->where('user_id', $employee->id)
        ->where('target_id', $record->id)
        ->value('message'))
        ->toBe('Pengajuan kamu ditolak oleh Manager. Alasan: Mohon lengkapi bukti.');
});

test('rejecting an overtime attendance request without a start time keeps the existing notification message', function () {
    $manager = mobileApprovalUser(1, 'office', 'manager');
    $employee = mobileApprovalUser(2, 'office');
    $record = mobileApprovalAbsensi($employee->id, 1, 'lembur');
    $record->forceFill(['base_salary' => 0, 'late_penalty' => 0])->save();

    Sanctum::actingAs($manager);

    $this->postJson("/api/v1/approvals/absensi/{$record->id}/reject", [
        'catatan_admin' => 'jam lembur perbaiki',
    ])->assertOk();

    expect(DB::table('notifications')
        ->where('user_id', $employee->id)
        ->where('target_id', $record->id)
        ->value('message'))
        ->toBe('Pengajuan kamu ditolak oleh Manager. Alasan: jam lembur perbaiki');
});

test('super admin can assign one active employee to each distinct approval stage', function () {
    $admin = mobileApprovalUser(1, 'office', null, 'super_admin');
    $supervisor = mobileApprovalUser(2, 'produksi');
    $manager = mobileApprovalUser(3, 'office');
    $hrga = mobileApprovalUser(4, 'office');

    $request = Request::create('/admin/approval-assignments', 'PUT', [
        'approvers' => [
            'supervisor' => $supervisor->id,
            'manager' => $manager->id,
            'hrga' => $hrga->id,
        ],
    ]);
    $request->setUserResolver(fn () => $admin);

    app(ApprovalAssignmentController::class)->update($request);

    expect($supervisor->fresh()->approval_role)->toBe('supervisor')
        ->and($manager->fresh()->approval_role)->toBe('manager')
        ->and($hrga->fresh()->approval_role)->toBe('hrga');
});

test('supervisor manager and hrga approvers can manage all approval-stage assignments', function () {
    $supervisor = mobileApprovalUser(1, 'produksi', 'supervisor');
    $manager = mobileApprovalUser(2, 'office', 'manager');
    $hrga = mobileApprovalUser(3, 'office', 'hrga');
    $approvers = [
        'supervisor' => $supervisor->id,
        'manager' => $manager->id,
        'hrga' => $hrga->id,
    ];

    foreach ([$supervisor, $manager, $hrga] as $approver) {
        $getRequest = Request::create('/admin/approval-assignments', 'GET');
        $getRequest->setUserResolver(fn () => $approver);

        expect(app(ApprovalAssignmentController::class)->index($getRequest)->name())
            ->toBe('admin.approval-assignments.index');

        $request = Request::create('/admin/approval-assignments', 'PUT', [
            'approvers' => $approvers,
        ]);
        $request->setUserResolver(fn () => $approver);

        app(ApprovalAssignmentController::class)->update($request);
    }

    expect($supervisor->fresh()->approval_role)->toBe('supervisor')
        ->and($manager->fresh()->approval_role)->toBe('manager')
        ->and($hrga->fresh()->approval_role)->toBe('hrga');
});

test('approval assignment cannot be changed by a non-super-admin or reused across stages', function () {
    $employee = mobileApprovalUser(1, 'office');
    $candidate = mobileApprovalUser(2, 'produksi');

    $request = Request::create('/admin/approval-assignments', 'PUT', [
        'approvers' => [
            'supervisor' => $candidate->id,
            'manager' => null,
            'hrga' => null,
        ],
    ]);
    $request->setUserResolver(fn () => $employee);

    expect(fn () => app(ApprovalAssignmentController::class)->update($request))
        ->toThrow(HttpException::class);

    $admin = mobileApprovalUser(3, 'office', null, 'super_admin');
    $duplicateRequest = Request::create('/admin/approval-assignments', 'PUT', [
        'approvers' => [
            'supervisor' => $candidate->id,
            'manager' => $candidate->id,
            'hrga' => null,
        ],
    ]);
    $duplicateRequest->setUserResolver(fn () => $admin);

    expect(fn () => app(ApprovalAssignmentController::class)->update($duplicateRequest))
        ->toThrow(ValidationException::class);
});

test('mobile overtime approval returns an empty proofs list when no photos are stored', function () {
    Storage::fake('public');
    $supervisor = mobileApprovalUser(1, 'produksi', 'supervisor');
    $employee = mobileApprovalUser(2, 'produksi');
    mobileApprovalAbsensi($employee->id, 1, 'lembur');

    Sanctum::actingAs($supervisor);

    $this->getJson('/api/v1/approvals')
        ->assertOk()
        ->assertJsonPath('items.0.request_type', 'lembur')
        ->assertJsonPath('items.0.proof', null)
        ->assertJsonPath('items.0.proofs', []);
});

test('mobile overtime approval returns the public storage URL for one stored photo', function () {
    Storage::fake('public');
    $supervisor = mobileApprovalUser(1, 'produksi', 'supervisor');
    $employee = mobileApprovalUser(2, 'produksi');
    $record = mobileApprovalAbsensi($employee->id, 1, 'lembur');
    $path = 'absensi_foto/overtime-1.jpg';
    Storage::disk('public')->put($path, 'photo');
    Storage::disk('public')->assertExists($path);
    $record->update(['foto_pulang' => $path]);
    $url = Storage::disk('public')->url($path);

    Sanctum::actingAs($supervisor);

    $this->getJson('/api/v1/approvals')
        ->assertOk()
        ->assertJsonPath('items.0.proof', $url)
        ->assertJsonPath('items.0.proofs', [$url]);
});

test('mobile overtime approval returns URLs for all five stored photos in upload order', function () {
    Storage::fake('public');
    $supervisor = mobileApprovalUser(1, 'produksi', 'supervisor');
    $employee = mobileApprovalUser(2, 'produksi');
    $record = mobileApprovalAbsensi($employee->id, 1, 'lembur');
    $photoFields = [
        'foto_pulang',
        'foto_pulang_2',
        'foto_pulang_3',
        'foto_pulang_4',
        'foto_pulang_5',
    ];
    $paths = [];

    foreach ($photoFields as $index => $field) {
        $path = 'absensi_foto/overtime-' . ($index + 1) . '.jpg';
        Storage::disk('public')->put($path, 'photo');
        Storage::disk('public')->assertExists($path);
        $paths[] = $path;
        $record->setAttribute($field, $path);
    }
    $record->save();
    $urls = array_map(fn (string $path) => Storage::disk('public')->url($path), $paths);

    Sanctum::actingAs($supervisor);

    $this->getJson('/api/v1/approvals')
        ->assertOk()
        ->assertJsonPath('items.0.proof', $urls[0])
        ->assertJsonPath('items.0.proofs', $urls);
});

test('mobile overtime approval does not return a URL for a missing stored photo', function () {
    Storage::fake('public');
    Log::spy();
    $supervisor = mobileApprovalUser(1, 'produksi', 'supervisor');
    $employee = mobileApprovalUser(2, 'produksi');
    $record = mobileApprovalAbsensi($employee->id, 1, 'lembur');
    $record->update(['foto_pulang' => 'absensi_foto/missing.jpg']);

    Sanctum::actingAs($supervisor);

    $this->getJson('/api/v1/approvals')
        ->assertOk()
        ->assertJsonPath('items.0.proof', null)
        ->assertJsonPath('items.0.proofs', []);

    Log::shouldHaveReceived('warning')
        ->once()
        ->with('Approval overtime proof file is missing from public storage.', [
            'absensi_id' => $record->id,
            'field' => 'foto_pulang',
            'stored_path' => 'absensi_foto/missing.jpg',
        ]);
});

test('mobile approval list includes only pending Saturday and Sunday check-ins without a request type', function () {
    Storage::fake('public');
    $supervisor = mobileApprovalUser(1, 'produksi', 'supervisor');
    $employee = mobileApprovalUser(2, 'produksi');
    $saturday = mobileWeekendAttendance($employee->id, '2026-12-12 09:00:00');
    $sunday = mobileWeekendAttendance($employee->id, '2026-12-13 09:00:00');
    mobileWeekendAttendance($employee->id, '2026-12-14 09:00:00');
    mobileWeekendAttendance($employee->id, '2026-12-13 10:00:00', 'approved');

    Sanctum::actingAs($supervisor);

    $this->getJson('/api/v1/approvals')
        ->assertOk()
        ->assertJsonCount(2, 'items')
        ->assertJsonFragment([
            'id' => $saturday->id,
            'request_type' => 'Absensi Masuk Hari Sabtu',
            'reason' => 'Absensi masuk hari Sabtu',
        ])
        ->assertJsonFragment([
            'id' => $sunday->id,
            'request_type' => 'Absensi Masuk Hari Minggu',
            'reason' => 'Absensi masuk hari Minggu',
        ]);
});

test('mobile approver can advance a pending weekend check-in through the existing approval workflow', function () {
    $supervisor = mobileApprovalUser(1, 'produksi', 'supervisor');
    $employee = mobileApprovalUser(2, 'produksi');
    $record = mobileWeekendAttendance($employee->id, '2026-12-13 09:00:00');

    Sanctum::actingAs($supervisor);

    $this->postJson("/api/v1/approvals/absensi/{$record->id}/approve")
        ->assertOk()
        ->assertJsonPath('status', 'success');

    expect($record->fresh()->current_approval_level)->toBe(2)
        ->and($record->fresh()->status_approval)->toBe('pending');
});
