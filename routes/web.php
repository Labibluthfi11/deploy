<?php

use App\Http\Controllers\Admin\AbsensiAdminController;
use App\Http\Controllers\Admin\ApprovalController;
use App\Http\Controllers\Admin\ApprovalAssignmentController;
use App\Http\Controllers\Admin\LeaveBalanceController;
use App\Http\Controllers\Admin\ManpowerController;
use App\Http\Controllers\Admin\SalarySlipAdminController;
use App\Http\Controllers\Admin\WorkRuleAdminController;
use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});


Route::get('/dashboard', function () {
    return redirect()->route('admin.absensi.index');
})->middleware(['auth', 'active.user', 'verified'])->name('dashboard');

Route::middleware(['auth', 'active.user'])->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

Route::middleware(['auth', 'active.user', 'admin', \App\Http\Middleware\ActivityLogMiddleware::class])->prefix('admin')->group(function () {

    Route::get('/manpower', [ManpowerController::class, 'index'])->name('admin.manpower.index');
    Route::get('/manpower/export', [ManpowerController::class, 'exportAllRooms'])->name('admin.manpower.export.all');
    Route::get('/manpower/departments/{department}/export', [ManpowerController::class, 'exportDepartment'])->name('admin.manpower.export.department');
    Route::get('/manpower/rooms/{room}/export', [ManpowerController::class, 'exportRoom'])->name('admin.manpower.export.room');
    Route::post('/manpower/departments', [ManpowerController::class, 'storeDepartment'])->name('admin.manpower.departments.store');
    Route::put('/manpower/departments/{department}', [ManpowerController::class, 'updateDepartment'])->name('admin.manpower.departments.update');
    Route::put('/manpower/departments/{department}/leader', [ManpowerController::class, 'updateDepartmentLeader'])->name('admin.manpower.departments.leader.update');
    Route::delete('/manpower/departments/{department}', [ManpowerController::class, 'destroyDepartment'])->name('admin.manpower.departments.destroy');
    Route::post('/manpower/rooms', [ManpowerController::class, 'storeRoom'])->name('admin.manpower.rooms.store');
    Route::put('/manpower/rooms/{room}', [ManpowerController::class, 'updateRoom'])->name('admin.manpower.rooms.update');
    Route::put('/manpower/rooms/{room}/leader', [ManpowerController::class, 'updateRoomLeader'])->name('admin.manpower.rooms.leader.update');
    Route::delete('/manpower/rooms/{room}', [ManpowerController::class, 'destroyRoom'])->name('admin.manpower.rooms.destroy');
    Route::put('/manpower/employees/{user}/assignment', [ManpowerController::class, 'assign'])->name('admin.manpower.assignment');
    Route::put('/manpower/employees/{user}/end-employment', [ManpowerController::class, 'endEmployment'])->name('admin.manpower.employees.end-employment');
    Route::put('/manpower/employees/{user}/restore-employment', [ManpowerController::class, 'restoreEmployment'])->name('admin.manpower.employees.restore-employment');

    Route::prefix('salary-slips')->name('admin.salary-slips.')->group(function () {
        Route::get('/', [SalarySlipAdminController::class, 'index'])->name('index');
        Route::post('/preview', [SalarySlipAdminController::class, 'preview'])->name('preview');
        Route::post('/issue', [SalarySlipAdminController::class, 'issue'])->name('issue');
    });

    Route::prefix('absensi')->group(function () {

        // ✅ Dashboard & List
        Route::get('/', [AbsensiAdminController::class, 'index'])->name('admin.absensi.index');
        Route::get('/freelance', [AbsensiAdminController::class, 'indexFreelance'])->name('admin.absensi.freelance');
        Route::get('/missing-checkouts', [AbsensiAdminController::class, 'missingCheckouts'])->name('admin.absensi.missing-checkouts');
        
        // 🛠️ EDIT JAM MASUK (Tadi salah nama jadi edit-checkin)
        Route::post('/{id}/update-checkin', [AbsensiAdminController::class, 'updateCheckIn'])
            ->name('admin.absensi.updateCheckIn');
        Route::post('/{id}/update-checkout', [AbsensiAdminController::class, 'updateCheckOut'])
            ->name('admin.absensi.updateCheckOut');

        // Detail absensi per user
        Route::get('/user/{user}', [AbsensiAdminController::class, 'show'])->name('admin.absensi.user')->middleware('block.pkl');

        Route::get('/recap', [AbsensiAdminController::class, 'recap'])->name('admin.absensi.recap');
        Route::get('/recap/export', [AbsensiAdminController::class, 'exportRecap'])->name('admin.absensi.recap.export')->middleware('block.pkl');
        
        Route::post('/bulk-export-detail', [AbsensiAdminController::class, 'bulkExportDetail'])->name('admin.absensi.bulk-export-detail')->middleware('block.pkl');
        Route::post('/bulk-export-simple', [AbsensiAdminController::class, 'bulkExportSimple'])->name('admin.absensi.bulk-export-simple');
        Route::get('/bulk-export-all-simple', [AbsensiAdminController::class, 'bulkExportAllSimple'])->name('admin.absensi.bulk-export-all-simple')->middleware('block.pkl');

        // 🔒 Khusus Super Admin
        Route::middleware('super_admin')->group(function () {
            Route::get('/organik', [AbsensiAdminController::class, 'indexOrganik'])->name('admin.absensi.organik');
            Route::get('/user/{user}/export-slip', [AbsensiAdminController::class, 'exportSlipGaji'])->name('admin.absensi.user.export-slip')->middleware('block.pkl');
            Route::get('/activity-logs', [\App\Http\Controllers\Admin\ActivityLogController::class, 'index'])->name('admin.activity_logs.index');
        });

    });

    Route::prefix('work-rules')->name('admin.work-rules.')->group(function () {
        Route::get('/', [WorkRuleAdminController::class, 'index'])->name('index');
        Route::post('/shifts', [WorkRuleAdminController::class, 'storeShift'])->name('shifts.store');
        Route::put('/shifts/{shift}', [WorkRuleAdminController::class, 'updateShift'])->name('shifts.update');
        Route::post('/pay-schemes', [WorkRuleAdminController::class, 'storePayScheme'])->name('pay-schemes.store');
        Route::put('/pay-schemes/{payScheme}', [WorkRuleAdminController::class, 'updatePayScheme'])->name('pay-schemes.update');
        Route::post('/assignments', [WorkRuleAdminController::class, 'storeAssignment'])->name('assignments.store');
        Route::put('/assignments/{assignment}/pay-scheme', [WorkRuleAdminController::class, 'updateAssignmentPayScheme'])->name('assignments.pay-scheme.update');
        Route::put('/assignments/{assignment}/schedule', [WorkRuleAdminController::class, 'updateAssignmentSchedule'])->name('assignments.schedule.update');
        Route::post('/single-shift-policy', [WorkRuleAdminController::class, 'storeSingleShiftPolicy'])->name('single-shift-policy.store');
        Route::post('/shift-overrides', [WorkRuleAdminController::class, 'storeOverride'])->name('shift-overrides.store');
        Route::post('/rotation-settings', [WorkRuleAdminController::class, 'storeRotationSetting'])->name('rotation-settings.store');
    });

    // HARI LIBUR
    Route::prefix('holidays')->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\HolidayController::class, 'index'])->name('admin.holidays.index');
        Route::get('/create', [\App\Http\Controllers\Admin\HolidayController::class, 'create'])->name('admin.holidays.create');
        Route::post('/', [\App\Http\Controllers\Admin\HolidayController::class, 'store'])->name('admin.holidays.store');
        Route::delete('/{id}', [\App\Http\Controllers\Admin\HolidayController::class, 'destroy'])->name('admin.holidays.destroy');
        Route::post('/sync', [\App\Http\Controllers\Admin\HolidayController::class, 'sync'])->name('admin.holidays.sync');
    });

    // IZIN KELUAR
    Route::prefix('izin-keluar')->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\IzinKeluarAdminController::class, 'index'])->name('admin.izin-keluar.index');
    });

    // APPROVAL ABSENSI
    Route::prefix('approval')->group(function () {
        Route::get('/supervisor', [ApprovalController::class, 'supervisor'])->name('admin.absensi.approval.supervisor');
        Route::get('/manager', [ApprovalController::class, 'manager'])->name('admin.absensi.approval.manager');
        Route::get('/hrga', [ApprovalController::class, 'hrga'])->name('admin.absensi.approval.hrga');

        Route::post('/{absensi}/{action}', [ApprovalController::class, 'handleAction'])
            ->name('admin.absensi.approval.action')
            ->where('action', 'approve|reject');

        Route::post('/bulk-approve', [ApprovalController::class, 'handleBulkAction'])->name('admin.absensi.approval.bulk-action');

        Route::post('/scheduled-lembur/{id}/{action}', [ApprovalController::class, 'handleScheduledLemburAction'])
            ->name('admin.absensi.approval.scheduled-lembur.action')
            ->where('action', 'approve|reject');
        Route::post('/izin-keluar/{id}/{action}', [ApprovalController::class, 'handleIzinKeluarAction'])
            ->name('admin.absensi.approval.izin-keluar.action')
            ->where('action', 'approve|reject');
    });

    // --- ABSENSI MANAGEMENT (Adjustment Gaji) ---
    Route::post('/absensi/{absensi}/adjustment', [AbsensiAdminController::class, 'updateAdjustment'])
        ->name('admin.absensi.update-adjustment');
        
    Route::patch('/cuti/{user}', [LeaveBalanceController::class, 'update'])
        ->name('admin.cuti.update');
});

Route::middleware(['auth', 'active.user', \App\Http\Middleware\ActivityLogMiddleware::class])
    ->prefix('admin')
    ->group(function () {
        Route::get('/approval-assignments', [ApprovalAssignmentController::class, 'index'])
            ->name('admin.approval-assignments.index');
        Route::put('/approval-assignments', [ApprovalAssignmentController::class, 'update'])
            ->name('admin.approval-assignments.update');
    });

require __DIR__ . '/auth.php';
