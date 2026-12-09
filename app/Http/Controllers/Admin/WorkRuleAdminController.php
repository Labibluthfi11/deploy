<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EmployeeShiftOverride;
use App\Models\EmployeeWorkAssignment;
use App\Models\PayScheme;
use App\Models\User;
use App\Models\WorkShift;
use App\Models\WorkShiftPolicy;
use App\Models\WorkShiftRotationSetting;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WorkRuleAdminController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'week' => ['nullable', 'date'],
        ]);
        $weekStart = Carbon::parse($filters['week'] ?? Carbon::today()->addWeek()->startOfWeek(Carbon::MONDAY))
            ->startOfWeek(Carbon::MONDAY);
        $weekEnd = $weekStart->copy()->endOfWeek(Carbon::SUNDAY);
        $shifts = WorkShift::withCount(['employeeAssignments', 'employeeOverrides'])
            ->orderBy('name')
            ->get();
        $activeShifts = $shifts->where('is_active', true);
        $defaultSingleShift = $activeShifts->first(
            fn (WorkShift $shift) => stripos($shift->name, 'pagi') !== false
        ) ?? $activeShifts->sortBy('starts_at')->first();
        $paySchemes = PayScheme::withCount('employeeAssignments')
            ->orderBy('name')
            ->get();
        $employees = User::query()
            ->where('is_active', true)
            ->whereNotIn('role', ['supervisor', 'manager', 'hrga', 'admin', 'super_admin', 'pkl'])
            ->orderBy('name')
            ->get(['id', 'name', 'id_karyawan', 'employment_type']);
        $nextWeekStart = Carbon::today()->startOfWeek(Carbon::MONDAY)->addWeek();
        $scheduleEffectiveFrom = $weekStart->greaterThan($nextWeekStart)
            ? $weekStart->copy()
            : $nextWeekStart->copy();
        $shiftPolicy = WorkShiftPolicy::forDate($weekStart);
        $scheduledShiftPolicy = WorkShiftPolicy::forDate($scheduleEffectiveFrom);
        $hasPolicyAfterViewedWeek = WorkShiftPolicy::query()
            ->whereDate('effective_from', '>', $weekEnd)
            ->exists();
        $overrideShifts = $hasPolicyAfterViewedWeek
            ? $shifts
            : $shifts->where('is_active', true);
        $transitionAssignments = EmployeeWorkAssignment::query()
            ->whereHas('user', fn ($query) => $query->where('is_active', true))
            ->where(function ($query) use ($scheduleEffectiveFrom) {
                $query->whereDate('effective_from', '>=', $scheduleEffectiveFrom)
                    ->orWhere(function ($query) use ($scheduleEffectiveFrom) {
                        $query->whereDate('effective_from', '<', $scheduleEffectiveFrom)
                            ->where(function ($query) use ($scheduleEffectiveFrom) {
                                $query->whereNull('effective_until')
                                    ->orWhereDate('effective_until', '>=', $scheduleEffectiveFrom);
                            });
                    });
            });
        $transitionEmployeeCount = (clone $transitionAssignments)
            ->distinct('user_id')
            ->count('user_id');
        $transitionOverrideCount = EmployeeShiftOverride::query()
            ->whereHas('user', fn ($query) => $query->where('is_active', true))
            ->whereDate('work_date', '>=', $scheduleEffectiveFrom)
            ->count();
        $scheduleRotationShifts = $this->rotationShiftsForWeek($scheduleEffectiveFrom);
        $overrides = EmployeeShiftOverride::with(['user:id,name,id_karyawan', 'workShift'])
            ->whereHas('user', fn ($query) => $query->where('is_active', true))
            ->whereDate('work_date', '>=', today())
            ->orderBy('work_date')
            ->limit(50)
            ->get();
        $rotationSetting = WorkShiftRotationSetting::with(['groupAShift', 'groupBShift'])
            ->whereDate('anchor_week_start', '<=', $weekStart)
            ->orderByDesc('anchor_week_start')
            ->first();
        $weekAssignments = EmployeeWorkAssignment::with(['user:id,name,id_karyawan,employment_type', 'workShift', 'payScheme'])
            ->whereHas('user', fn ($query) => $query->where('is_active', true))
            ->whereDate('effective_from', '<=', $weekEnd)
            ->where(function ($query) use ($weekStart) {
                $query->whereNull('effective_until')
                    ->orWhereDate('effective_until', '>=', $weekStart);
            })
            ->orderBy('user_id')
            ->orderByDesc('effective_from')
            ->get()
            ->groupBy('user_id')
            ->map(fn ($employeeAssignments) => $employeeAssignments->first())
            ->values();
        $employeeScheduleGroups = [
            [
                'key' => 'A',
                'title' => 'Grup A',
                'assignments' => $weekAssignments
                    ->where('schedule_mode', 'rolling')
                    ->where('rotation_group', 'A')
                    ->values(),
            ],
            [
                'key' => 'B',
                'title' => 'Grup B',
                'assignments' => $weekAssignments
                    ->where('schedule_mode', 'rolling')
                    ->where('rotation_group', 'B')
                    ->values(),
            ],
            [
                'key' => 'fixed',
                'title' => 'Jadwal Tetap',
                'assignments' => $weekAssignments
                    ->where('schedule_mode', 'fixed')
                    ->values(),
            ],
        ];
        $rotationShifts = [];
        if ($rotationSetting) {
            $weekOffset = intdiv((int) $rotationSetting->anchor_week_start->diffInDays($weekStart), 7);
            $groupAShift = $weekOffset % 2 === 0
                ? $rotationSetting->groupAShift
                : $rotationSetting->groupBShift;
            $groupBShift = $weekOffset % 2 === 0
                ? $rotationSetting->groupBShift
                : $rotationSetting->groupAShift;
            $rotationShifts = ['A' => $groupAShift, 'B' => $groupBShift];
        }

        return view('admin.work-rules.index', compact(
            'shifts',
            'defaultSingleShift',
            'paySchemes',
            'employees',
            'overrides',
            'weekStart',
            'weekEnd',
            'rotationSetting',
            'weekAssignments',
            'employeeScheduleGroups',
            'scheduleEffectiveFrom',
            'scheduleRotationShifts',
            'rotationShifts',
            'shiftPolicy',
            'scheduledShiftPolicy',
            'overrideShifts',
            'transitionEmployeeCount',
            'transitionOverrideCount'
        ));
    }

    public function storeShift(Request $request)
    {
        $data = $this->validateShift($request);
        if ($data['is_active'] && WorkShiftPolicy::query()->exists()) {
            throw ValidationException::withMessages([
                'is_active' => 'Template shift baru harus tetap nonaktif selama kebijakan satu shift berlaku.',
            ]);
        }
        $data['crosses_midnight'] = $data['ends_at'] <= $data['starts_at'];

        WorkShift::create($data);

        return $this->redirectWithSuccess('Template shift berhasil ditambahkan.');
    }

    public function updateShift(Request $request, WorkShift $shift)
    {
        $data = $this->validateShift($request, $shift);
        $data['crosses_midnight'] = $data['ends_at'] <= $data['starts_at'];

        $latestPolicy = WorkShiftPolicy::query()->orderByDesc('effective_from')->first();
        if ($latestPolicy &&
            (($shift->id !== $latestPolicy->work_shift_id && $data['is_active']) ||
             ($shift->id === $latestPolicy->work_shift_id && !$data['is_active']))) {
            throw ValidationException::withMessages([
                'is_active' => 'Template shift tidak dapat diaktifkan atau dinonaktifkan selama kebijakan satu shift berlaku.',
            ]);
        }

        $shift->update($data);

        return $this->redirectWithSuccess('Template shift berhasil diperbarui.');
    }

    public function storePayScheme(Request $request)
    {
        PayScheme::create($this->validatePayScheme($request));

        return $this->redirectWithSuccess('Skema upah berhasil ditambahkan.');
    }

    public function updatePayScheme(Request $request, PayScheme $payScheme)
    {
        $payScheme->update($this->validatePayScheme($request, $payScheme));

        return $this->redirectWithSuccess('Skema upah berhasil diperbarui.');
    }

    public function storeAssignment(Request $request)
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'work_shift_id' => ['required', 'integer', 'exists:work_shifts,id'],
            'pay_scheme_id' => ['nullable', 'integer', 'exists:pay_schemes,id'],
            'effective_from' => ['required', 'date'],
            'schedule_mode' => ['required', 'in:fixed,rolling'],
        ]);

        $effectiveFrom = Carbon::parse($data['effective_from'])->startOfDay();
        $this->ensurePolicyAssignment($data['work_shift_id'], $data['schedule_mode'], $effectiveFrom);

        DB::transaction(function () use ($data, $effectiveFrom) {
            $user = User::query()->lockForUpdate()->findOrFail($data['user_id']);
            if (!$user->is_active) {
                throw ValidationException::withMessages([
                    'user_id' => 'Pilih karyawan yang masih aktif.',
                ]);
            }
            $shift = WorkShift::query()->findOrFail($data['work_shift_id']);
            if (!$shift->is_active) {
                throw ValidationException::withMessages([
                    'work_shift_id' => 'Shift yang dipilih harus aktif.',
                ]);
            }
            $this->ensurePolicyAssignment($shift->id, $data['schedule_mode'], $effectiveFrom);

            $isOrganic = $user->kategori_absensi === 'organik';
            $payScheme = $isOrganic || empty($data['pay_scheme_id'])
                ? null
                : PayScheme::query()->findOrFail($data['pay_scheme_id']);

            if (!$isOrganic && !$payScheme) {
                throw ValidationException::withMessages([
                    'pay_scheme_id' => 'Pilih skema upah aktif untuk karyawan non-organik.',
                ]);
            }
            if ($payScheme && !$payScheme->is_active) {
                throw ValidationException::withMessages([
                    'pay_scheme_id' => 'Skema upah yang dipilih harus aktif.',
                ]);
            }
            $rotationGroup = $data['schedule_mode'] === 'rolling'
                ? $this->rotationGroupForShift($shift, $effectiveFrom)
                : null;

            $sameStartExists = EmployeeWorkAssignment::query()
                ->where('user_id', $user->id)
                ->whereDate('effective_from', $effectiveFrom)
                ->exists();

            if ($sameStartExists) {
                throw ValidationException::withMessages([
                    'effective_from' => 'Sudah ada penetapan untuk karyawan ini pada tanggal mulai tersebut.',
                ]);
            }

            $previous = EmployeeWorkAssignment::query()
                ->where('user_id', $user->id)
                ->whereDate('effective_from', '<', $effectiveFrom)
                ->where(function ($query) use ($effectiveFrom) {
                    $query->whereNull('effective_until')
                        ->orWhereDate('effective_until', '>=', $effectiveFrom);
                })
                ->orderByDesc('effective_from')
                ->lockForUpdate()
                ->first();

            $next = EmployeeWorkAssignment::query()
                ->where('user_id', $user->id)
                ->whereDate('effective_from', '>', $effectiveFrom)
                ->orderBy('effective_from')
                ->first();

            if ($previous) {
                $previous->update([
                    'effective_until' => $effectiveFrom->copy()->subDay()->toDateString(),
                ]);
            }

            EmployeeWorkAssignment::create([
                'user_id' => $user->id,
                'work_shift_id' => $shift->id,
                'pay_scheme_id' => $payScheme?->id,
                'effective_from' => $effectiveFrom->toDateString(),
                'effective_until' => $next
                    ? Carbon::parse($next->effective_from)->subDay()->toDateString()
                    : null,
                'schedule_mode' => $data['schedule_mode'],
                'rotation_group' => $rotationGroup,
            ]);

            EmployeeShiftOverride::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', $effectiveFrom)
                ->delete();
        });

        return $this->redirectWithSuccess('Penetapan shift dan skema upah berhasil disimpan.');
    }

    public function updateAssignmentPayScheme(Request $request, EmployeeWorkAssignment $assignment)
    {
        $data = $request->validate([
            'pay_scheme_id' => ['nullable', 'integer', 'exists:pay_schemes,id'],
            'week' => ['nullable', 'date'],
        ]);

        DB::transaction(function () use ($assignment, $data) {
            $currentAssignment = EmployeeWorkAssignment::query()
                ->lockForUpdate()
                ->findOrFail($assignment->id);
            $currentAssignment->loadMissing('user');
            if (!$currentAssignment->user->is_active) {
                throw ValidationException::withMessages([
                    'assignment' => 'Penetapan karyawan nonaktif tidak dapat diubah.',
                ]);
            }

            if ($currentAssignment->user->kategori_absensi === 'organik') {
                $currentAssignment->update(['pay_scheme_id' => null]);
                return;
            }

            if (empty($data['pay_scheme_id'])) {
                throw ValidationException::withMessages([
                    'pay_scheme_id' => 'Pilih skema upah untuk karyawan non-organik.',
                ]);
            }

            $payScheme = PayScheme::query()->findOrFail($data['pay_scheme_id']);
            if (!$payScheme->is_active) {
                throw ValidationException::withMessages([
                    'pay_scheme_id' => 'Skema upah yang dipilih harus aktif.',
                ]);
            }

            $currentAssignment->update(['pay_scheme_id' => $payScheme->id]);
        });

        return redirect()
            ->route('admin.work-rules.index', array_filter(['week' => $data['week'] ?? null]))
            ->with('success', 'Skema upah pada penetapan ini berhasil diperbarui.');
    }

    public function updateAssignmentSchedule(Request $request, EmployeeWorkAssignment $assignment)
    {
        $data = $request->validate([
            'effective_from' => ['required', 'date'],
            'schedule_mode' => ['required', 'in:fixed,rolling'],
            'work_shift_id' => ['required', 'integer', 'exists:work_shifts,id'],
        ]);

        $effectiveFrom = Carbon::parse($data['effective_from'])->startOfDay();
        $nextWeekStart = Carbon::today()->startOfWeek(Carbon::MONDAY)->addWeek();
        if ($effectiveFrom->dayOfWeekIso !== Carbon::MONDAY || $effectiveFrom->lt($nextWeekStart)) {
            throw ValidationException::withMessages([
                'effective_from' => 'Perubahan pola harus mulai hari Senin minggu depan atau setelahnya.',
            ]);
        }
        $this->ensurePolicyAssignment($data['work_shift_id'], $data['schedule_mode'], $effectiveFrom);

        DB::transaction(function () use ($assignment, $data, $effectiveFrom) {
            $currentAssignment = EmployeeWorkAssignment::query()
                ->lockForUpdate()
                ->findOrFail($assignment->id);
            $currentAssignment->loadMissing('user');
            if (!$currentAssignment->user->is_active) {
                throw ValidationException::withMessages([
                    'assignment' => 'Penetapan karyawan nonaktif tidak dapat diubah.',
                ]);
            }
            $isOrganic = $currentAssignment->user->kategori_absensi === 'organik';
            $shift = WorkShift::query()->findOrFail($data['work_shift_id']);

            if (!$shift->is_active) {
                throw ValidationException::withMessages([
                    'work_shift_id' => 'Shift yang dipilih harus aktif.',
                ]);
            }
            $this->ensurePolicyAssignment($shift->id, $data['schedule_mode'], $effectiveFrom);

            $rotationGroup = $data['schedule_mode'] === 'rolling'
                ? $this->rotationGroupForShift($shift, $effectiveFrom)
                : null;

            if (
                $effectiveFrom->lt($currentAssignment->effective_from->copy()->startOfDay())
                || (
                    $currentAssignment->effective_until
                    && $effectiveFrom->gt($currentAssignment->effective_until->copy()->startOfDay())
                )
            ) {
                throw ValidationException::withMessages([
                    'effective_from' => 'Tanggal mulai berada di luar masa berlaku penetapan ini. Pilih penetapan yang berlaku pada tanggal tersebut.',
                ]);
            }

            $schedule = [
                'work_shift_id' => $shift->id,
                'schedule_mode' => $data['schedule_mode'],
                'rotation_group' => $rotationGroup,
            ];

            if ($effectiveFrom->equalTo($currentAssignment->effective_from->copy()->startOfDay())) {
                $currentAssignment->update($schedule + ($isOrganic ? ['pay_scheme_id' => null] : []));
                return;
            }

            $assignmentEnd = $currentAssignment->effective_until?->toDateString();
            $previousEnd = $effectiveFrom->copy()->subDay()->toDateString();
            $currentAssignment->update(['effective_until' => $previousEnd]);

            EmployeeWorkAssignment::create([
                'user_id' => $currentAssignment->user_id,
                'work_shift_id' => $shift->id,
                'pay_scheme_id' => $isOrganic ? null : $currentAssignment->pay_scheme_id,
                'effective_from' => $effectiveFrom->toDateString(),
                'effective_until' => $assignmentEnd,
                ...$schedule,
            ]);
        });

        return redirect()
            ->route('admin.work-rules.index', ['week' => $effectiveFrom->toDateString()])
            ->with('success', 'Shift dan pola karyawan berhasil diperbarui tanpa mengubah skema upah.');
    }

    private function rotationGroupForShift(WorkShift $shift, Carbon $effectiveFrom): string
    {
        $rotationShifts = $this->rotationShiftsForWeek($effectiveFrom);
        if (!$rotationShifts) {
            throw ValidationException::withMessages([
                'work_shift_id' => 'Atur shift rotasi Grup A dan B terlebih dahulu untuk minggu tersebut.',
            ]);
        }

        foreach ($rotationShifts as $group => $rotationShift) {
            if ((int) $rotationShift->id === (int) $shift->id) {
                return $group;
            }
        }

        throw ValidationException::withMessages([
            'work_shift_id' => 'Untuk pola rolling, pilih salah satu shift rotasi yang berlaku pada minggu mulai.',
        ]);
    }

    private function rotationShiftsForWeek(Carbon $date): array
    {
        $weekStart = $date->copy()->startOfWeek(Carbon::MONDAY);
        $rotation = WorkShiftRotationSetting::query()
            ->whereDate('anchor_week_start', '<=', $weekStart)
            ->orderByDesc('anchor_week_start')
            ->with(['groupAShift', 'groupBShift'])
            ->first();

        if (!$rotation) {
            return [];
        }

        $weekOffset = intdiv((int) $rotation->anchor_week_start->diffInDays($weekStart), 7);
        $groupAIsOnFirstShift = $weekOffset % 2 === 0;

        return [
            'A' => $groupAIsOnFirstShift ? $rotation->groupAShift : $rotation->groupBShift,
            'B' => $groupAIsOnFirstShift ? $rotation->groupBShift : $rotation->groupAShift,
        ];
    }

    public function storeRotationSetting(Request $request)
    {
        $data = $request->validate([
            'anchor_week_start' => ['required', 'date'],
            'group_a_shift_id' => ['required', 'integer', 'different:group_b_shift_id', 'exists:work_shifts,id'],
            'group_b_shift_id' => ['required', 'integer', 'exists:work_shifts,id'],
        ]);

        $anchorWeekStart = Carbon::parse($data['anchor_week_start'])->startOfDay();
        $nextWeekStart = Carbon::today()->startOfWeek(Carbon::MONDAY)->addWeek();
        if (!$anchorWeekStart->isMonday() || $anchorWeekStart->lt($nextWeekStart)) {
            throw ValidationException::withMessages([
                'anchor_week_start' => 'Tanggal mulai rotasi harus hari Senin minggu depan atau setelahnya.',
            ]);
        }
        if (WorkShiftPolicy::forDate($anchorWeekStart)) {
            throw ValidationException::withMessages([
                'anchor_week_start' => 'Rotasi tidak dapat diatur selama kebijakan satu shift berlaku.',
            ]);
        }

        $shifts = WorkShift::query()
            ->whereIn('id', [$data['group_a_shift_id'], $data['group_b_shift_id']])
            ->where('is_active', true)
            ->count();
        if ($shifts !== 2) {
            throw ValidationException::withMessages([
                'group_a_shift_id' => 'Pilih dua template shift yang aktif dan berbeda.',
            ]);
        }

        WorkShiftRotationSetting::updateOrCreate(
            ['anchor_week_start' => $anchorWeekStart->toDateString()],
            [
                'group_a_shift_id' => $data['group_a_shift_id'],
                'group_b_shift_id' => $data['group_b_shift_id'],
                'created_by' => $request->user()->id,
            ]
        );

        return redirect()
            ->route('admin.work-rules.index', ['week' => $anchorWeekStart->toDateString()])
            ->with('success', 'Pola rolling mingguan berhasil disimpan.');
    }

    public function storeOverride(Request $request)
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'work_shift_id' => ['required', 'integer', 'exists:work_shifts,id'],
            'work_date' => ['required', 'date'],
        ]);

        $shift = WorkShift::query()->findOrFail($data['work_shift_id']);
        $workDate = Carbon::parse($data['work_date']);
        if (WorkShiftPolicy::forDate($workDate)) {
            throw ValidationException::withMessages([
                'work_date' => 'Jadwal khusus per orang dinonaktifkan selama kebijakan satu shift berlaku.',
            ]);
        }
        $hasLaterPolicy = WorkShiftPolicy::query()
            ->whereDate('effective_from', '>', $workDate)
            ->exists();
        if (!$shift->is_active && !$hasLaterPolicy) {
            throw ValidationException::withMessages([
                'work_shift_id' => 'Shift yang dipilih tidak aktif.',
            ]);
        }

        $hasAssignment = EmployeeWorkAssignment::query()
            ->where('user_id', $data['user_id'])
            ->whereDate('effective_from', '<=', $data['work_date'])
            ->where(function ($query) use ($data) {
                $query->whereNull('effective_until')
                    ->orWhereDate('effective_until', '>=', $data['work_date']);
            })
            ->exists();
        if (!$hasAssignment) {
            throw ValidationException::withMessages([
                'work_date' => 'Tetapkan shift dan skema upah karyawan sebelum membuat jadwal khusus.',
            ]);
        }

        EmployeeShiftOverride::updateOrCreate(
            [
                'user_id' => $data['user_id'],
                'work_date' => $data['work_date'],
            ],
            [
                'work_shift_id' => $shift->id,
                'created_by' => $request->user()->id,
            ]
        );

        return $this->redirectWithSuccess('Jadwal shift khusus berhasil disimpan.');
    }

    public function storeSingleShiftPolicy(Request $request)
    {
        $data = $request->validate([
            'effective_from' => ['required', 'date'],
            'work_shift_id' => ['required', 'integer', 'exists:work_shifts,id'],
            'confirm' => ['required', 'accepted'],
        ]);

        $effectiveFrom = Carbon::parse($data['effective_from'])->startOfDay();
        $nextWeekStart = Carbon::today()->startOfWeek(Carbon::MONDAY)->addWeek();
        if (!$effectiveFrom->isMonday() || $effectiveFrom->lt($nextWeekStart)) {
            throw ValidationException::withMessages([
                'effective_from' => 'Perubahan massal harus mulai hari Senin minggu depan atau setelahnya.',
            ]);
        }

        $targetShift = WorkShift::query()->findOrFail($data['work_shift_id']);
        if (!$targetShift->is_active) {
            throw ValidationException::withMessages([
                'work_shift_id' => 'Pilih template shift yang aktif.',
            ]);
        }

        $assignmentCount = 0;
        $overrideCount = 0;
        DB::transaction(function () use ($request, $data, $effectiveFrom, &$assignmentCount, &$overrideCount) {
            $shift = WorkShift::query()->whereKey($data['work_shift_id'])->lockForUpdate()->firstOrFail();
            if (!$shift->is_active) {
                throw ValidationException::withMessages([
                    'work_shift_id' => 'Pilih template shift yang aktif.',
                ]);
            }

            if (WorkShiftPolicy::query()->whereDate('effective_from', '>', $effectiveFrom)->exists()) {
                throw ValidationException::withMessages([
                    'effective_from' => 'Ada kebijakan shift lain yang sudah dijadwalkan setelah tanggal ini. Selesaikan perubahan itu terlebih dahulu.',
                ]);
            }

            $assignments = EmployeeWorkAssignment::query()
                ->whereHas('user', fn ($query) => $query->where('is_active', true))
                ->where(function ($query) use ($effectiveFrom) {
                    $query->whereDate('effective_from', '>=', $effectiveFrom)
                        ->orWhere(function ($query) use ($effectiveFrom) {
                            $query->whereDate('effective_from', '<', $effectiveFrom)
                                ->where(function ($query) use ($effectiveFrom) {
                                    $query->whereNull('effective_until')
                                        ->orWhereDate('effective_until', '>=', $effectiveFrom);
                                });
                        });
                })
                ->orderBy('user_id')
                ->orderBy('effective_from')
                ->lockForUpdate()
                ->get()
                ->groupBy('user_id');

            $assignmentCount = $assignments->count();
            foreach ($assignments as $employeeAssignments) {
                $coveringAssignments = $employeeAssignments->filter(
                    fn (EmployeeWorkAssignment $assignment) => $assignment->effective_from->lt($effectiveFrom)
                        && (!$assignment->effective_until || $assignment->effective_until->gte($effectiveFrom))
                );

                if ($coveringAssignments->count() > 1) {
                    throw ValidationException::withMessages([
                        'effective_from' => 'Ada penetapan shift yang tumpang tindih. Periksa riwayat penetapan sebelum melanjutkan.',
                    ]);
                }

                $futureAssignments = $employeeAssignments->filter(
                    fn (EmployeeWorkAssignment $assignment) => $assignment->effective_from->gte($effectiveFrom)
                )->values();

                if ($coveringAssignments->isNotEmpty()) {
                    $current = $coveringAssignments->first();
                    $nextFuture = $futureAssignments->first();
                    if ($nextFuture &&
                        (!$current->effective_until || $current->effective_until->gte($nextFuture->effective_from))) {
                        throw ValidationException::withMessages([
                            'effective_from' => 'Ada penetapan shift yang tumpang tindih. Periksa riwayat penetapan sebelum melanjutkan.',
                        ]);
                    }

                    $currentEnd = $current->effective_until?->toDateString();
                    $current->update(['effective_until' => $effectiveFrom->copy()->subDay()->toDateString()]);

                    EmployeeWorkAssignment::create([
                        'user_id' => $current->user_id,
                        'work_shift_id' => $shift->id,
                        'pay_scheme_id' => $current->pay_scheme_id,
                        'effective_from' => $effectiveFrom->toDateString(),
                        'effective_until' => $currentEnd,
                        'schedule_mode' => 'fixed',
                        'rotation_group' => null,
                    ]);
                }

                foreach ($futureAssignments as $futureAssignment) {
                    $futureAssignment->update([
                        'work_shift_id' => $shift->id,
                        'schedule_mode' => 'fixed',
                        'rotation_group' => null,
                    ]);
                }
            }

            $overrideCount = EmployeeShiftOverride::query()
                ->whereHas('user', fn ($query) => $query->where('is_active', true))
                ->whereDate('work_date', '>=', $effectiveFrom)
                ->count();
            EmployeeShiftOverride::query()
                ->whereHas('user', fn ($query) => $query->where('is_active', true))
                ->whereDate('work_date', '>=', $effectiveFrom)
                ->delete();

            WorkShift::query()
                ->where('id', '!=', $shift->id)
                ->update(['is_active' => false]);

            WorkShiftPolicy::updateOrCreate(
                ['effective_from' => $effectiveFrom->toDateString()],
                [
                    'work_shift_id' => $shift->id,
                    'created_by' => $request->user()->id,
                ]
            );
        });

        return redirect()
            ->route('admin.work-rules.index', ['week' => $effectiveFrom->toDateString()])
            ->with(
                'success',
                "Shift {$targetShift->name} berlaku permanen mulai {$effectiveFrom->format('d M Y')}. {$assignmentCount} karyawan dengan penetapan diperbarui; {$overrideCount} jadwal khusus mendatang dihapus."
            );
    }

    private function ensurePolicyAssignment(int $shiftId, string $scheduleMode, Carbon $effectiveFrom): void
    {
        $policy = WorkShiftPolicy::forDate($effectiveFrom);
        if (!$policy) {
            return;
        }

        if ((int) $policy->work_shift_id !== $shiftId || $scheduleMode !== 'fixed') {
            throw ValidationException::withMessages([
                'work_shift_id' => "Kebijakan satu shift berlaku: gunakan {$policy->workShift->name} dengan pola tetap.",
            ]);
        }
    }

    private function validateShift(Request $request, ?WorkShift $shift = null): array
    {
        $uniqueName = 'unique:work_shifts,name';
        if ($shift) {
            $uniqueName .= ',' . $shift->id;
        }

        return $request->validate([
            'name' => ['required', 'string', 'max:100', $uniqueName],
            'starts_at' => ['required', 'date_format:H:i'],
            'ends_at' => ['required', 'date_format:H:i'],
            'break_starts_at' => ['nullable', 'date_format:H:i', 'required_with:break_ends_at'],
            'break_ends_at' => ['nullable', 'date_format:H:i', 'required_with:break_starts_at'],
            'is_active' => ['nullable', 'boolean'],
        ]) + [
            'is_active' => $request->boolean('is_active'),
        ];
    }

    private function validatePayScheme(Request $request, ?PayScheme $payScheme = null): array
    {
        $uniqueName = 'unique:pay_schemes,name';
        if ($payScheme) {
            $uniqueName .= ',' . $payScheme->id;
        }

        return $request->validate([
            'name' => ['required', 'string', 'max:100', $uniqueName],
            'daily_salary' => ['required', 'numeric', 'min:0', 'max:9999999999.99'],
            'standard_work_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'late_rounding_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'overtime_rounding_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'weekend_daily_multiplier' => ['required', 'numeric', 'min:0', 'max:100'],
            'overtime_multiplier' => ['required', 'numeric', 'min:0', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
        ]) + [
            'is_active' => $request->boolean('is_active'),
        ];
    }

    private function redirectWithSuccess(string $message)
    {
        return redirect()->route('admin.work-rules.index')->with('success', $message);
    }
}
