<?php

namespace App\Http\Controllers\Admin;

use App\Exports\ManpowerSheetExport;
use App\Exports\ManpowerWorkbookExport;
use App\Http\Controllers\Controller;
use App\Models\Absensi;
use App\Models\ActivityLog;
use App\Models\Department;
use App\Models\EmployeePlacement;
use App\Models\EmployeeShiftOverride;
use App\Models\EmployeeWorkAssignment;
use App\Models\Room;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ManpowerController extends Controller
{
    private const EXCLUDED_ROLES = ['supervisor', 'manager', 'hrga', 'admin', 'super_admin', 'pkl'];

    public function index(Request $request): View
    {
        $this->ensureAdmin($request);

        $employees = $this->activeManpowerEmployeesQuery()
            ->with(['currentPlacement.department.leader', 'currentPlacement.room.department'])
            ->orderBy('name')
            ->get();

        $attendanceStatusByUserId = $this->attendanceStatusByUserId($employees->pluck('id'));
        $presentUserIds = array_keys(array_filter(
            $attendanceStatusByUserId,
            fn (string $status) => $status === 'Hadir'
        ));
        $leaveStatusByUserId = $attendanceStatusByUserId;

        $presentLookup = array_fill_keys($presentUserIds, true);
        $departments = Department::query()
            ->where('is_active', true)
            ->with([
                'leader',
                'rooms' => fn ($query) => $query->where('is_active', true)->with('leader')->orderBy('name'),
            ])
            ->orderBy('name')
            ->get();
        $departmentIdQuery = $request->query('department_id');
        $requestedDepartmentId = is_scalar($departmentIdQuery) ? (int) $departmentIdQuery : 0;
        $selectedDepartmentId = $departments->contains('id', $requestedDepartmentId)
            ? $requestedDepartmentId
            : $departments->first()?->id;

        foreach ($departments as $department) {
            $department->setRelation('leaderCandidates', $employees->filter(
                fn (User $employee) => $employee->currentPlacement?->department_id === $department->id
                    && ($employee->currentPlacement?->room_id === null
                        || ($employee->currentPlacement?->room?->is_active
                            && $employee->currentPlacement->room->department_id === $department->id))
            )->values());

            $directEmployees = $employees->filter(
                fn (User $employee) => $employee->currentPlacement?->department_id === $department->id
                    && $employee->currentPlacement?->room_id === null
            )->values();

            $department->setRelation('directEmployees', $directEmployees);
            $department->setAttribute(
                'direct_present_count',
                $directEmployees->filter(fn (User $employee) => isset($presentLookup[$employee->id]))->count()
            );

            foreach ($department->rooms as $room) {
                $roomEmployees = $employees->filter(
                    fn (User $employee) => $employee->currentPlacement?->room_id === $room->id
                )->values();

                $room->setRelation('employees', $roomEmployees);
                $room->setAttribute(
                    'present_count',
                    $roomEmployees->filter(fn (User $employee) => isset($presentLookup[$employee->id]))->count()
                );
            }
        }

        $placedEmployees = $employees->filter(fn (User $employee) => $employee->currentPlacement !== null);
        $poolEmployees = $employees->filter(fn (User $employee) => $employee->currentPlacement === null)->values();

        return view('admin.manpower.index', [
            'departments' => $departments,
            'selectedDepartmentId' => $selectedDepartmentId,
            'poolEmployees' => $poolEmployees,
            'presentUserIds' => $presentUserIds,
            'leaveStatusByUserId' => $leaveStatusByUserId,
            'totalPlaced' => $placedEmployees->count(),
            'totalPresent' => $placedEmployees->filter(fn (User $employee) => isset($presentLookup[$employee->id]))->count(),
            'assignmentHistory' => EmployeePlacement::query()
                ->whereNotNull('ended_at')
                ->with(['user', 'department', 'room'])
                ->orderByDesc('ended_at')
                ->limit(50)
                ->get(),
            'inactiveEmployees' => User::query()
                ->where('is_active', false)
                ->where(function ($query) {
                    $query->whereNull('is_admin')->orWhere('is_admin', false);
                })
                ->whereNotIn('role', self::EXCLUDED_ROLES)
                ->orderByDesc('employment_ended_at')
                ->orderBy('name')
                ->get(['id', 'name', 'id_karyawan', 'departemen', 'employment_ended_at', 'employment_end_snapshot']),
        ]);
    }

    public function exportRoom(Request $request, Room $room): BinaryFileResponse
    {
        $this->ensureAdmin($request);
        abort_unless(
            $room->is_active && $room->department()->where('is_active', true)->exists(),
            404
        );

        $room->load(['department.leader', 'leader']);
        $employees = $this->roomEmployees($room->id);
        $attendanceStatuses = $this->attendanceStatusByUserId($employees->pluck('id'));
        $employeeRows = $this->employeeExportRows($employees, $room, $attendanceStatuses);
        $reportDate = Carbon::now('Asia/Jakarta');
        $presentCount = count(array_filter(
            $attendanceStatuses,
            fn (string $status) => $status === 'Hadir'
        ));

        return Excel::download(
            new ManpowerSheetExport(
                rows: $employeeRows,
                columnHeadings: ['No', 'ID Karyawan', 'Nama Karyawan', 'Tipe Karyawan', 'Departemen', 'Leader Departemen', 'Ruangan / Tim', 'Leader Ruangan', 'Status Kehadiran'],
                widths: ['A' => 7, 'B' => 18, 'C' => 28, 'D' => 18, 'E' => 24, 'F' => 28, 'G' => 24, 'H' => 28, 'I' => 24],
                reportTitle: 'DATA MANPOWER - '.mb_strtoupper($room->name),
                reportSubtitle: sprintf(
                    'Departemen: %s · Leader Departemen: %s · Leader Ruangan: %s · Karyawan: %d · Hadir: %d · %s',
                    $room->department->name,
                    $room->department->leader?->name ?? 'Belum ditentukan',
                    $room->leader?->name ?? 'Belum ditentukan',
                    $employees->count(),
                    $presentCount,
                    $reportDate->format('d M Y')
                ),
                sheetTitle: 'Data Ruangan',
                statusColumn: 'I',
            ),
            sprintf(
                'manpower-ruangan-%s-%s.xlsx',
                Str::slug($room->name) ?: "room-{$room->id}",
                $reportDate->format('Ymd')
            )
        );
    }

    public function exportDepartment(Request $request, Department $department): BinaryFileResponse
    {
        $this->ensureAdmin($request);
        abort_unless($department->is_active, 404);

        $rooms = $this->activeRoomsQuery()
            ->where('department_id', $department->id)
            ->get()
            ->sortBy(fn (Room $room) => $room->name)
            ->values();

        return $this->downloadRoomsWorkbook(
            $rooms,
            'manpower-departemen-'.(Str::slug($department->name) ?: "department-{$department->id}"),
            'DEPARTEMEN '.mb_strtoupper($department->name),
            "Departemen: {$department->name}",
            $department->id
        );
    }

    public function exportAllRooms(Request $request): BinaryFileResponse
    {
        $this->ensureAdmin($request);

        $rooms = $this->activeRoomsQuery()
            ->get()
            ->sortBy(fn (Room $room) => $room->department->name.'|'.$room->name)
            ->values();

        return $this->downloadRoomsWorkbook(
            $rooms,
            'manpower-semua-departemen',
            'SELURUH DEPARTEMEN',
            'Seluruh departemen dan ruangan aktif'
        );
    }

    private function activeRoomsQuery(): Builder
    {
        return Room::query()
            ->where('is_active', true)
            ->whereHas('department', fn ($query) => $query->where('is_active', true))
            ->with(['department.leader', 'leader'])
            ->orderBy('name');
    }

    private function downloadRoomsWorkbook(
        Collection $rooms,
        string $filename,
        string $scopeTitle,
        string $scopeDescription,
        ?int $departmentScopeId = null,
    ): BinaryFileResponse {
        $roomIds = $rooms->pluck('id');
        $departments = Department::query()
            ->where('is_active', true)
            ->when($departmentScopeId !== null, fn ($query) => $query->whereKey($departmentScopeId))
            ->with('leader')
            ->orderBy('name')
            ->get();
        $employees = $rooms->isEmpty()
            ? collect()
            : $this->activeManpowerEmployeesQuery()
                ->whereHas('currentPlacement', function ($query) use ($roomIds) {
                    $query->whereIn('room_id', $roomIds)
                        ->whereHas('room', fn ($roomQuery) => $roomQuery
                            ->where('is_active', true)
                            ->whereHas('department', fn ($departmentQuery) => $departmentQuery->where('is_active', true)));
                })
                ->with(['currentPlacement.department', 'currentPlacement.room.department'])
                ->orderBy('name')
                ->get();
        $departmentEmployees = $this->departmentTeamEmployees($departments->pluck('id'));

        $allEmployees = $employees->concat($departmentEmployees);
        $attendanceStatuses = $this->attendanceStatusByUserId($allEmployees->pluck('id'));
        $employeesByRoom = $employees->groupBy(
            fn (User $employee) => $employee->currentPlacement->room_id
        );
        $departmentEmployeesByDepartment = $departmentEmployees->groupBy(
            fn (User $employee) => $employee->currentPlacement->department_id
        );
        $roomsByDepartment = $rooms->groupBy('department_id');
        $summaryRows = [];
        $employeeRows = [];
        $presentTotal = 0;

        foreach ($departments as $department) {
            $departmentRooms = $roomsByDepartment->get($department->id, collect());
            $departmentTeam = $departmentEmployeesByDepartment->get($department->id, collect());

            if ($departmentRooms->isEmpty() && $departmentTeam->isEmpty()) {
                $summaryRows[] = [
                    $department->name,
                    $department->leader?->name ?? 'Belum ditentukan',
                    'Belum ada ruangan aktif',
                    '',
                    0,
                    0,
                    'Belum ada karyawan',
                ];
            }

            foreach ($departmentRooms as $room) {
                $roomEmployees = $employeesByRoom->get($room->id, collect());
                $roomPresentCount = $roomEmployees->filter(
                    fn (User $employee) => ($attendanceStatuses[$employee->id] ?? null) === 'Hadir'
                )->count();
                $presentTotal += $roomPresentCount;
                $summaryRows[] = [
                    $department->name,
                    $department->leader?->name ?? 'Belum ditentukan',
                    $room->name,
                    $room->leader?->name ?? 'Belum ditentukan',
                    $roomEmployees->count(),
                    $roomPresentCount,
                    $roomEmployees->pluck('name')->join(', ') ?: 'Belum ada karyawan',
                ];
                $employeeRows = array_merge(
                    $employeeRows,
                    $this->employeeExportRows($roomEmployees, $room, $attendanceStatuses, count($employeeRows) + 1)
                );
            }

            if ($departmentTeam->isNotEmpty()) {
                $teamPresentCount = $departmentTeam->filter(
                    fn (User $employee) => ($attendanceStatuses[$employee->id] ?? null) === 'Hadir'
                )->count();
                $presentTotal += $teamPresentCount;
                $summaryRows[] = [
                    $department->name,
                    $department->leader?->name ?? 'Belum ditentukan',
                    'Tim departemen',
                    '',
                    $departmentTeam->count(),
                    $teamPresentCount,
                    $departmentTeam->pluck('name')->join(', '),
                ];
                $employeeRows = array_merge(
                    $employeeRows,
                    $this->employeeExportRows($departmentTeam, null, $attendanceStatuses, count($employeeRows) + 1)
                );
            }
        }

        $summaryRows[] = ['', 'TOTAL', '', '', count($employeeRows), $presentTotal, ''];
        $reportDate = Carbon::now('Asia/Jakarta');

        return Excel::download(
            new ManpowerWorkbookExport(
                $summaryRows,
                $employeeRows,
                $reportDate->format('d M Y'),
                $scopeTitle,
                $scopeDescription
            ),
            $filename.'-'.$reportDate->format('Ymd').'.xlsx'
        );
    }

    public function endEmployment(Request $request, User $user): RedirectResponse
    {
        $this->ensureAdmin($request);
        $data = $request->validate([
            'employment_ended_at' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ], [
            'employment_ended_at.required' => 'Tanggal terakhir bekerja wajib diisi.',
            'employment_ended_at.before_or_equal' => 'Tanggal terakhir bekerja tidak boleh di masa depan.',
        ]);
        $endDate = Carbon::createFromFormat('Y-m-d', $data['employment_ended_at'], 'Asia/Jakarta');

        $employee = DB::transaction(function () use ($user, $endDate) {
            $employee = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_unless(
                $employee->is_active
                    && ! $employee->is_admin
                    && ! in_array($employee->role, self::EXCLUDED_ROLES, true),
                404
            );

            $snapshot = [
                'is_active' => (bool) $employee->is_active,
                'employment_ended_at' => $employee->employment_ended_at?->toDateString(),
                'ended_at' => $endDate->toDateString(),
                'placements' => EmployeePlacement::query()
                    ->where('user_id', $employee->id)
                    ->whereNull('ended_at')
                    ->lockForUpdate()
                    ->get(['id', 'ended_at'])
                    ->map(fn (EmployeePlacement $placement) => [
                        'id' => $placement->id,
                        'ended_at' => $placement->ended_at?->toDateTimeString(),
                    ])
                    ->all(),
                'work_assignments' => EmployeeWorkAssignment::query()
                    ->where('user_id', $employee->id)
                    ->whereDate('effective_from', '<=', $endDate->toDateString())
                    ->where(function ($query) use ($endDate) {
                        $query->whereNull('effective_until')
                            ->orWhereDate('effective_until', '>=', $endDate->toDateString());
                    })
                    ->lockForUpdate()
                    ->get(['id', 'effective_until'])
                    ->map(fn (EmployeeWorkAssignment $assignment) => [
                        'id' => $assignment->id,
                        'effective_until' => $assignment->effective_until?->toDateString(),
                    ])
                    ->all(),
                'room_leaders' => Room::query()
                    ->where('leader_user_id', $employee->id)
                    ->lockForUpdate()
                    ->get(['id', 'leader_user_id'])
                    ->map(fn (Room $room) => [
                        'id' => $room->id,
                        'leader_user_id' => $room->leader_user_id,
                    ])
                    ->all(),
                'department_leaders' => Department::query()
                    ->where('leader_user_id', $employee->id)
                    ->lockForUpdate()
                    ->get(['id', 'leader_user_id'])
                    ->map(fn (Department $department) => [
                        'id' => $department->id,
                        'leader_user_id' => $department->leader_user_id,
                    ])
                    ->all(),
                'shift_overrides' => DB::table('employee_shift_overrides')
                    ->where('user_id', $employee->id)
                    ->whereDate('work_date', '>', $endDate->toDateString())
                    ->lockForUpdate()
                    ->get()
                    ->map(fn ($override) => (array) $override)
                    ->all(),
            ];

            $employee->update([
                'is_active' => false,
                'approval_role' => null,
                'employment_ended_at' => $endDate->toDateString(),
                'employment_end_snapshot' => $snapshot,
            ]);

            EmployeePlacement::query()
                ->where('user_id', $employee->id)
                ->whereNull('ended_at')
                ->lockForUpdate()
                ->get()
                ->each(fn (EmployeePlacement $placement) => $placement->update([
                    'ended_at' => $endDate->copy()->endOfDay(),
                ]));

            Room::query()
                ->where('leader_user_id', $employee->id)
                ->update(['leader_user_id' => null]);

            Department::query()
                ->where('leader_user_id', $employee->id)
                ->update(['leader_user_id' => null]);

            EmployeeWorkAssignment::query()
                ->where('user_id', $employee->id)
                ->whereDate('effective_from', '<=', $endDate->toDateString())
                ->where(function ($query) use ($endDate) {
                    $query->whereNull('effective_until')
                        ->orWhereDate('effective_until', '>=', $endDate->toDateString());
                })
                ->update(['effective_until' => $endDate->toDateString()]);

            EmployeeShiftOverride::query()
                ->where('user_id', $employee->id)
                ->whereDate('work_date', '>', $endDate->toDateString())
                ->delete();

            $employee->tokens()->delete();

            return $employee;
        });

        ActivityLog::log('End Employment', "Karyawan: {$employee->name}", [
            'user_id' => $employee->id,
            'employment_ended_at' => $endDate->toDateString(),
        ]);

        return back()->with('status', "Masa kerja {$employee->name} diakhiri. Riwayat dan data karyawan tetap tersimpan.");
    }

    public function restoreEmployment(Request $request, User $user): RedirectResponse
    {
        $this->ensureAdmin($request);

        $result = DB::transaction(function () use ($user) {
            $employee = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_unless(
                ! $employee->is_active
                    && ! $employee->is_admin
                    && ! in_array($employee->role, self::EXCLUDED_ROLES, true),
                404
            );

            $snapshot = $employee->employment_end_snapshot;
            if (! is_array($snapshot) || empty($snapshot['ended_at'])) {
                $endedDate = $employee->employment_ended_at?->toDateString();
                if (! $endedDate) {
                    throw ValidationException::withMessages([
                        'restore' => 'Tanggal pengakhiran tidak tersedia. Periksa data karyawan sebelum memulihkan akun.',
                    ]);
                }

                $hasActivePlacement = EmployeePlacement::query()
                    ->where('user_id', $employee->id)
                    ->whereNull('ended_at')
                    ->exists();
                $placementToRestore = null;
                if (! $hasActivePlacement) {
                    $placementToRestore = EmployeePlacement::query()
                        ->where('user_id', $employee->id)
                        ->whereDate('ended_at', $endedDate)
                        ->orderByDesc('started_at')
                        ->lockForUpdate()
                        ->get()
                        ->first(fn (EmployeePlacement $placement) => $placement->ended_at?->format('H:i:s') === '23:59:59');
                }

                if ($placementToRestore) {
                    $placementToRestore->update(['ended_at' => null]);
                }

                $employee->update([
                    'is_active' => true,
                    'employment_ended_at' => null,
                ]);

                ActivityLog::log('Restore Legacy Employment', "Karyawan: {$employee->name}", [
                    'user_id' => $employee->id,
                    'employment_ended_at' => $endedDate,
                    'restored_placement_id' => $placementToRestore?->id,
                    'manual_review_required' => ['work_assignments', 'shift_overrides', 'room_leader', 'department_leader'],
                ]);

                return [
                    'employee' => $employee,
                    'legacy' => true,
                    'placement_restored' => $placementToRestore !== null,
                ];
            }

            $hasActivePlacement = EmployeePlacement::query()
                ->where('user_id', $employee->id)
                ->whereNull('ended_at')
                ->exists();
            if ($hasActivePlacement && ! empty($snapshot['placements'])) {
                throw ValidationException::withMessages([
                    'restore' => 'Pemulihan dibatalkan karena karyawan sudah memiliki penempatan aktif. Periksa perubahan terbaru terlebih dahulu.',
                ]);
            }

            foreach ($snapshot['placements'] ?? [] as $placementSnapshot) {
                $placement = EmployeePlacement::query()
                    ->where('user_id', $employee->id)
                    ->whereKey($placementSnapshot['id'])
                    ->lockForUpdate()
                    ->first();

                if (! $placement || $placement->ended_at?->toDateString() !== $snapshot['ended_at']) {
                    throw ValidationException::withMessages([
                        'restore' => 'Pemulihan dibatalkan karena riwayat penempatan sudah berubah. Periksa data karyawan terlebih dahulu.',
                    ]);
                }
            }

            foreach ($snapshot['work_assignments'] ?? [] as $assignmentSnapshot) {
                $assignment = EmployeeWorkAssignment::query()
                    ->where('user_id', $employee->id)
                    ->whereKey($assignmentSnapshot['id'])
                    ->lockForUpdate()
                    ->first();

                if (! $assignment || $assignment->effective_until?->toDateString() !== $snapshot['ended_at']) {
                    throw ValidationException::withMessages([
                        'restore' => 'Pemulihan dibatalkan karena jadwal kerja sudah berubah. Periksa data karyawan terlebih dahulu.',
                    ]);
                }

                $originalEffectiveUntil = $assignmentSnapshot['effective_until'];
                $hasOverlappingAssignment = EmployeeWorkAssignment::query()
                    ->where('user_id', $employee->id)
                    ->where('id', '!=', $assignment->id)
                    ->whereDate('effective_from', '<=', $originalEffectiveUntil ?? '9999-12-31')
                    ->where(function ($query) use ($assignment) {
                        $query->whereNull('effective_until')
                            ->orWhereDate('effective_until', '>=', $assignment->effective_from->toDateString());
                    })
                    ->exists();

                if ($hasOverlappingAssignment) {
                    throw ValidationException::withMessages([
                        'restore' => 'Pemulihan dibatalkan karena ada jadwal kerja lain yang bertabrakan. Periksa jadwal sebelum mencoba lagi.',
                    ]);
                }
            }

            foreach ($snapshot['room_leaders'] ?? [] as $leaderSnapshot) {
                $room = Room::query()->whereKey($leaderSnapshot['id'])->lockForUpdate()->first();
                if (! $room) {
                    throw ValidationException::withMessages([
                        'restore' => 'Pemulihan dibatalkan karena ruangan asal sudah tidak tersedia. Periksa struktur manpower terlebih dahulu.',
                    ]);
                }

                if (
                    $room->leader_user_id !== null
                    && (int) $room->leader_user_id !== (int) $leaderSnapshot['leader_user_id']
                ) {
                    throw ValidationException::withMessages([
                        'restore' => 'Pemulihan dibatalkan karena leader ruangan asal sudah berubah. Periksa penempatan sebelum mencoba lagi.',
                    ]);
                }
            }

            foreach ($snapshot['department_leaders'] ?? [] as $leaderSnapshot) {
                $department = Department::query()->whereKey($leaderSnapshot['id'])->lockForUpdate()->first();
                if (! $department) {
                    throw ValidationException::withMessages([
                        'restore' => 'Pemulihan dibatalkan karena departemen asal sudah tidak tersedia. Periksa struktur manpower terlebih dahulu.',
                    ]);
                }

                if (
                    $department->leader_user_id !== null
                    && (int) $department->leader_user_id !== (int) $leaderSnapshot['leader_user_id']
                ) {
                    throw ValidationException::withMessages([
                        'restore' => 'Pemulihan dibatalkan karena leader departemen asal sudah berubah. Periksa penempatan sebelum mencoba lagi.',
                    ]);
                }
            }

            foreach ($snapshot['shift_overrides'] ?? [] as $overrideSnapshot) {
                $exists = DB::table('employee_shift_overrides')
                    ->where('user_id', $employee->id)
                    ->whereDate('work_date', $overrideSnapshot['work_date'])
                    ->exists();

                if ($exists) {
                    throw ValidationException::withMessages([
                        'restore' => 'Pemulihan dibatalkan karena jadwal khusus pada tanggal yang sama sudah dibuat. Periksa jadwal sebelum mencoba lagi.',
                    ]);
                }
            }

            foreach ($snapshot['placements'] ?? [] as $placementSnapshot) {
                EmployeePlacement::query()
                    ->where('user_id', $employee->id)
                    ->whereKey($placementSnapshot['id'])
                    ->update(['ended_at' => $placementSnapshot['ended_at']]);
            }

            foreach ($snapshot['work_assignments'] ?? [] as $assignmentSnapshot) {
                EmployeeWorkAssignment::query()
                    ->where('user_id', $employee->id)
                    ->whereKey($assignmentSnapshot['id'])
                    ->update(['effective_until' => $assignmentSnapshot['effective_until']]);
            }

            foreach ($snapshot['room_leaders'] ?? [] as $leaderSnapshot) {
                Room::query()
                    ->whereKey($leaderSnapshot['id'])
                    ->whereNull('leader_user_id')
                    ->update(['leader_user_id' => $leaderSnapshot['leader_user_id']]);
            }

            foreach ($snapshot['department_leaders'] ?? [] as $leaderSnapshot) {
                Department::query()
                    ->whereKey($leaderSnapshot['id'])
                    ->whereNull('leader_user_id')
                    ->update(['leader_user_id' => $leaderSnapshot['leader_user_id']]);
            }

            foreach ($snapshot['shift_overrides'] ?? [] as $overrideSnapshot) {
                unset($overrideSnapshot['id']);
                DB::table('employee_shift_overrides')->insert($overrideSnapshot);
            }

            $employee->update([
                'is_active' => $snapshot['is_active'],
                'employment_ended_at' => $snapshot['employment_ended_at'],
                'employment_end_snapshot' => null,
            ]);

            ActivityLog::log('Restore Employment', "Karyawan: {$employee->name}", [
                'user_id' => $employee->id,
                'employment_ended_at' => $snapshot['ended_at'],
                'restored' => [
                    'placements' => count($snapshot['placements'] ?? []),
                    'work_assignments' => count($snapshot['work_assignments'] ?? []),
                    'room_leaders' => count($snapshot['room_leaders'] ?? []),
                    'department_leaders' => count($snapshot['department_leaders'] ?? []),
                    'shift_overrides' => count($snapshot['shift_overrides'] ?? []),
                ],
            ]);

            return [
                'employee' => $employee,
                'legacy' => false,
                'placement_restored' => count($snapshot['placements'] ?? []) > 0,
            ];
        });

        if ($result['legacy']) {
            $placementMessage = $result['placement_restored']
                ? ' Penempatan terakhir yang dikenali ikut dipulihkan.'
                : ' Penempatan tidak dapat dikenali dengan aman dan perlu diatur manual.';

            return back()->with(
                'status',
                "Akun {$result['employee']->name} berhasil dipulihkan.{$placementMessage} Jadwal kerja, jadwal khusus, serta leader ruangan dan departemen wajib diperiksa manual. Karyawan perlu login kembali."
            );
        }

        return back()->with(
            'status',
            "Akun {$result['employee']->name} berhasil dipulihkan. Karyawan perlu login kembali karena token lama telah dicabut."
        );
    }

    public function storeDepartment(Request $request): RedirectResponse
    {
        $this->ensureAdmin($request);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', 'unique:departments,name'],
        ]);

        Department::create($data);

        return back()->with('status', 'Departemen berhasil ditambahkan.');
    }

    public function updateDepartment(Request $request, Department $department): RedirectResponse
    {
        $this->ensureAdmin($request);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('departments', 'name')->ignore($department->id)],
        ]);

        DB::transaction(function () use ($department, $data) {
            $oldName = $department->name;
            $department->update($data);

            if ($oldName !== $data['name']) {
                User::where('departemen', $oldName)->update(['departemen' => $data['name']]);
            }
        });

        return back()->with('status', 'Nama departemen berhasil diperbarui.');
    }

    public function updateDepartmentLeader(Request $request, Department $department): RedirectResponse
    {
        $this->ensureAdmin($request);
        abort_unless($department->is_active, 404);

        $data = $request->validate([
            'leader_user_id' => ['nullable', 'integer'],
        ]);
        $leaderId = $data['leader_user_id'] ?? null;

        DB::transaction(function () use ($department, $leaderId) {
            $lockedDepartment = Department::query()->whereKey($department->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedDepartment->is_active, 404);

            if ($leaderId !== null) {
                $isEligibleLeader = $this->activeManpowerEmployeesQuery()
                    ->whereKey($leaderId)
                    ->whereHas('currentPlacement', function ($query) use ($lockedDepartment) {
                        $query->where('department_id', $lockedDepartment->id)
                            ->where(function ($placementQuery) use ($lockedDepartment) {
                                $placementQuery->whereNull('room_id')
                                    ->orWhereHas('room', fn ($roomQuery) => $roomQuery
                                        ->where('is_active', true)
                                        ->where('department_id', $lockedDepartment->id)
                                        ->whereHas('department', fn ($departmentQuery) => $departmentQuery->where('is_active', true)));
                            });
                    })
                    ->exists();

                if (! $isEligibleLeader) {
                    throw ValidationException::withMessages([
                        'leader_user_id' => 'Pilih karyawan aktif yang ditempatkan di departemen ini.',
                    ]);
                }
            }

            $lockedDepartment->update(['leader_user_id' => $leaderId]);
        });

        return back()->with('status', 'Leader departemen berhasil diperbarui.');
    }

    public function destroyDepartment(Request $request, Department $department): RedirectResponse
    {
        $this->ensureAdmin($request);

        DB::transaction(function () use ($department) {
            $roomIds = $department->rooms()->pluck('id');
            $activePlacementUserIds = EmployeePlacement::query()
                ->where(function ($query) use ($department, $roomIds) {
                    $query->where('department_id', $department->id)
                        ->orWhereIn('room_id', $roomIds);
                })
                ->whereNull('ended_at')
                ->pluck('user_id');

            User::query()
                ->where(function ($query) use ($activePlacementUserIds, $department) {
                    $query->whereIn('id', $activePlacementUserIds)
                        ->orWhere('departemen', $department->name);
                })
                ->update(['departemen' => null]);

            EmployeePlacement::query()
                ->where(function ($query) use ($department, $roomIds) {
                    $query->where('department_id', $department->id)
                        ->orWhereIn('room_id', $roomIds);
                })
                ->delete();

            $department->rooms()->delete();
            $department->delete();
        });

        return redirect()
            ->route('admin.manpower.index', ['manage' => 1])
            ->with('status', 'Departemen, ruangan, dan riwayat penempatannya berhasil dihapus.');
    }

    public function storeRoom(Request $request): RedirectResponse
    {
        $this->ensureAdmin($request);

        $data = $request->validate([
            'department_id' => ['required', 'integer', Rule::exists('departments', 'id')->where('is_active', true)],
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('rooms', 'name')->where('department_id', $request->input('department_id')),
            ],
        ]);

        Room::create($data);

        return back()->with('status', 'Ruangan berhasil ditambahkan.');
    }

    public function updateRoom(Request $request, Room $room): RedirectResponse
    {
        $this->ensureAdmin($request);

        $data = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('rooms', 'name')
                    ->where('department_id', $room->department_id)
                    ->ignore($room->id),
            ],
        ]);

        $room->update($data);

        return back()->with('status', 'Nama ruangan berhasil diperbarui.');
    }

    public function updateRoomLeader(Request $request, Room $room): RedirectResponse
    {
        $this->ensureAdmin($request);

        $data = $request->validate([
            'leader_user_id' => ['nullable', 'integer'],
        ]);
        $leaderId = $data['leader_user_id'] ?? null;

        DB::transaction(function () use ($room, $leaderId) {
            $lockedRoom = Room::query()->whereKey($room->id)->lockForUpdate()->firstOrFail();

            if ($leaderId !== null) {
                $isEligibleLeader = User::query()
                    ->whereKey($leaderId)
                    ->where('is_active', true)
                    ->where(function ($query) {
                        $query->whereNull('is_admin')->orWhere('is_admin', false);
                    })
                    ->whereNotIn('role', self::EXCLUDED_ROLES)
                    ->whereHas('currentPlacement', fn ($query) => $query->where('room_id', $lockedRoom->id))
                    ->exists();

                if (! $isEligibleLeader) {
                    throw ValidationException::withMessages([
                        'leader_user_id' => 'Pilih karyawan aktif yang ditempatkan di ruangan ini.',
                    ]);
                }
            }

            $lockedRoom->update(['leader_user_id' => $leaderId]);
        });

        return back()->with('status', 'Leader ruangan berhasil diperbarui.');
    }

    public function destroyRoom(Request $request, Room $room): RedirectResponse
    {
        $this->ensureAdmin($request);

        DB::transaction(function () use ($room) {
            $assignedUserIds = EmployeePlacement::query()
                ->where('room_id', $room->id)
                ->whereNull('ended_at')
                ->pluck('user_id');

            Department::query()
                ->whereKey($room->department_id)
                ->whereIn('leader_user_id', $assignedUserIds)
                ->update(['leader_user_id' => null]);

            EmployeePlacement::query()
                ->where('room_id', $room->id)
                ->delete();

            $room->delete();
        });

        return redirect()
            ->route('admin.manpower.index', [
                'manage' => 1,
                'department_id' => $room->department_id,
            ])
            ->with('status', 'Ruangan dan seluruh riwayat penempatannya berhasil dihapus.');
    }

    public function assign(Request $request, User $user): RedirectResponse
    {
        $this->ensureAdmin($request);

        abort_unless(
            $user->is_active && ! in_array($user->role, self::EXCLUDED_ROLES, true),
            404
        );

        $data = $request->validate([
            'destination' => ['required', 'string', 'max:64'],
        ]);

        $department = null;
        $room = null;
        if ($data['destination'] === 'pool') {
            // Pool is represented by closing the active placement without creating another one.
        } elseif (preg_match('/\Adepartment:(\d+)\z/', $data['destination'], $matches)) {
            $department = Department::query()
                ->where('is_active', true)
                ->findOrFail((int) $matches[1]);
        } elseif (preg_match('/\Aroom:(\d+)\z/', $data['destination'], $matches)) {
            $room = Room::with('department')
                ->where('is_active', true)
                ->whereHas('department', fn ($query) => $query->where('is_active', true))
                ->findOrFail((int) $matches[1]);
            $department = $room->department;
        } else {
            throw ValidationException::withMessages([
                'destination' => 'Pilih Pool Uji Coba, departemen, atau ruangan yang tersedia.',
            ]);
        }

        DB::transaction(function () use ($user, $department, $room, $request) {
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $currentPlacement = EmployeePlacement::query()
                ->where('user_id', $lockedUser->id)
                ->whereNull('ended_at')
                ->lockForUpdate()
                ->first();

            if ($currentPlacement?->department_id === $department?->id &&
                $currentPlacement?->room_id === $room?->id) {
                return;
            }

            if ($currentPlacement?->room_id !== null &&
                $currentPlacement->room_id !== $room?->id) {
                Room::query()
                    ->whereKey($currentPlacement->room_id)
                    ->where('leader_user_id', $lockedUser->id)
                    ->update(['leader_user_id' => null]);
            }

            if ($currentPlacement !== null && $currentPlacement->department_id !== $department?->id) {
                Department::query()
                    ->whereKey($currentPlacement->department_id)
                    ->where('leader_user_id', $lockedUser->id)
                    ->update(['leader_user_id' => null]);
            }

            $now = now();
            $currentPlacement?->update(['ended_at' => $now]);

            if ($department) {
                $lockedUser->update(['departemen' => $department->name]);

                EmployeePlacement::create([
                    'user_id' => $lockedUser->id,
                    'department_id' => $department->id,
                    'room_id' => $room?->id,
                    'assigned_by' => $request->user()->id,
                    'started_at' => $now,
                ]);
            }
        });

        return back()->with(
            'status',
            $department
                ? 'Penempatan karyawan berhasil diperbarui.'
                : 'Karyawan dipindahkan ke Pool Uji Coba.'
        );
    }

    private function activeManpowerEmployeesQuery(): Builder
    {
        return User::query()
            ->where('is_active', true)
            ->where(function ($query) {
                $query->whereNull('is_admin')->orWhere('is_admin', false);
            })
            ->whereNotIn('role', self::EXCLUDED_ROLES);
    }

    private function roomEmployees(int $roomId): Collection
    {
        return $this->activeManpowerEmployeesQuery()
            ->whereHas('currentPlacement', function ($query) use ($roomId) {
                $query->where('room_id', $roomId)
                    ->whereHas('room', fn ($roomQuery) => $roomQuery
                        ->where('is_active', true)
                        ->whereHas('department', fn ($departmentQuery) => $departmentQuery->where('is_active', true)));
            })
            ->with(['currentPlacement.department', 'currentPlacement.room.department'])
            ->orderBy('name')
            ->get();
    }

    private function departmentTeamEmployees(Collection $departmentIds): Collection
    {
        if ($departmentIds->isEmpty()) {
            return collect();
        }

        return $this->activeManpowerEmployeesQuery()
            ->whereHas('currentPlacement', fn ($query) => $query
                ->whereNull('room_id')
                ->whereIn('department_id', $departmentIds))
            ->with('currentPlacement.department.leader')
            ->orderBy('name')
            ->get();
    }

    private function attendanceStatusByUserId(iterable $userIds): array
    {
        $userIds = collect($userIds)->map(fn ($id) => (int) $id)->all();
        if ($userIds === []) {
            return [];
        }

        $presentUserIds = Absensi::query()
            ->whereIn('user_id', $userIds)
            ->whereDate('check_in_at', now('Asia/Jakarta')->toDateString())
            ->where('status', 'hadir')
            ->where('status_approval', 'approved')
            ->whereNull('parent_id')
            ->distinct()
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $leaveStatusByUserId = Absensi::query()
            ->whereIn('user_id', $userIds)
            ->whereDate('check_in_at', now('Asia/Jakarta')->toDateString())
            ->whereIn('status', ['izin', 'sakit'])
            ->whereIn('status_approval', ['pending', 'approved', 'rejected'])
            ->orderByDesc('id')
            ->get(['user_id', 'status', 'status_approval'])
            ->unique('user_id')
            ->mapWithKeys(fn (Absensi $absence) => [
                (int) $absence->user_id => ucfirst($absence->status)
                    .($absence->status_approval === 'pending' ? ' · Pending' : '')
                    .($absence->status_approval === 'rejected' ? ' · Ditolak' : ''),
            ])
            ->all();

        return array_replace($leaveStatusByUserId, array_fill_keys($presentUserIds, 'Hadir'));
    }

    private function employeeExportRows(
        Collection $employees,
        ?Room $room,
        array $attendanceStatuses,
        int $startNumber = 1,
    ): array {
        return $employees
            ->sortBy('name')
            ->values()
            ->map(function (User $employee, int $index) use ($room, $startNumber, $attendanceStatuses) {
                $department = $room?->department ?? $employee->currentPlacement?->department;

                return [
                    $startNumber + $index,
                    $employee->id_karyawan ?: '-',
                    $employee->name,
                    ucfirst($employee->employment_type ?: '-'),
                    $department?->name ?? '-',
                    $department?->leader?->name ?? 'Belum ditentukan',
                    $room?->name ?? 'Tim departemen',
                    $room ? ($room->leader?->name ?? 'Belum ditentukan') : '',
                    $attendanceStatuses[$employee->id] ?? 'Belum terverifikasi',
                ];
            })
            ->all();
    }

    private function ensureAdmin(Request $request): void
    {
        abort_unless($request->user()?->isAnyAdmin(), 403);
    }
}
