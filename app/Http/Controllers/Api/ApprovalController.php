<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Admin\ApprovalController as AdminApprovalController;
use App\Http\Controllers\Controller;
use App\Models\Absensi;
use App\Models\IzinKeluar;
use App\Models\ScheduledLembur;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ApprovalController extends Controller
{
    private const APPROVAL_LEVELS = [
        'produksi' => [
            'supervisor' => 1,
            'manager' => 2,
            'hrga' => 3,
        ],
        'office' => [
            'manager' => 1,
            'hrga' => 2,
        ],
    ];

    public function index(Request $request): JsonResponse
    {
        $approver = $this->requireApprover($request);

        $absensi = $this->applyStageScope(
            Absensi::query()
                ->with('user')
                ->where('status_approval', 'pending')
                ->where('user_id', '!=', $approver->id),
            $approver
        )->get()
            ->filter(fn (Absensi $record) => $record->isApprovalRequest()
                || $this->pendingWeekendAttendanceDay($record) !== null)
            ->map(fn (Absensi $record) => $this->formatAbsensi($record))
            ->values();

        $scheduledLembur = $this->applyStageScope(
            ScheduledLembur::query()
                ->with('user')
                ->where('status', 'pending')
                ->where('user_id', '!=', $approver->id),
            $approver
        )->orderBy('tanggal_lembur')
            ->get()
            ->map(fn (ScheduledLembur $record) => $this->formatScheduledLembur($record))
            ->values();

        $izinKeluar = $this->applyStageScope(
            IzinKeluar::query()
                ->with('user')
                ->where('status_izin', 'selesai')
                ->where('status_approval', 'pending')
                ->where('user_id', '!=', $approver->id),
            $approver
        )->orderBy('waktu_keluar')
            ->get()
            ->map(fn (IzinKeluar $record) => $this->formatIzinKeluar($record))
            ->values();

        return response()->json([
            'approval_role' => $approver->approval_role,
            'items' => $absensi
                ->concat($scheduledLembur)
                ->concat($izinKeluar)
                ->sortBy('created_at')
                ->values(),
        ]);
    }

    public function act(Request $request, string $type, int $id, string $action): JsonResponse
    {
        $request->headers->set('Accept', 'application/json');
        $approver = $this->requireApprover($request);
        abort_unless(in_array($action, ['approve', 'reject'], true), 404);

        if ($action === 'reject') {
            $request->validate([
                'catatan_admin' => ['required', 'string', 'min:5'],
            ]);
        }

        return DB::transaction(function () use ($request, $approver, $type, $id, $action) {
            $record = match ($type) {
                'absensi' => Absensi::query()->with('user')->whereKey($id)->lockForUpdate()->firstOrFail(),
                'scheduled-lembur' => ScheduledLembur::query()->with('user')->whereKey($id)->lockForUpdate()->firstOrFail(),
                'izin-keluar' => IzinKeluar::query()->with('user')->whereKey($id)->lockForUpdate()->firstOrFail(),
                default => abort(404),
            };

            $this->authorizeRecord($approver, $record, $type);

            $adminController = app(AdminApprovalController::class);
            $response = match ($type) {
                'absensi' => $adminController->handleAction($request, $record, $action),
                'scheduled-lembur' => $adminController->handleScheduledLemburAction($request, $id, $action),
                'izin-keluar' => $adminController->handleIzinKeluarAction($request, $id, $action),
            };

            abort_unless($response instanceof JsonResponse, 500, 'Approval action did not return a JSON response.');

            return $response;
        });
    }

    private function requireApprover(Request $request): User
    {
        $approver = $request->user();
        abort_unless(
            $approver instanceof User && in_array($approver->approval_role, ['supervisor', 'manager', 'hrga'], true),
            403,
            'Akun ini tidak memiliki tugas approval.'
        );

        return $approver;
    }

    private function authorizeRecord(User $approver, Absensi|ScheduledLembur|IzinKeluar $record, string $type): void
    {
        abort_unless($record->user, 404);
        abort_if($record->user_id === $approver->id, 403, 'Tidak dapat memproses pengajuan sendiri.');

        $role = $approver->approval_role;
        $location = strtolower((string) ($record->user->work_location ?: 'office'));
        $location = $location === 'produksi' ? 'produksi' : 'office';
        $expectedLevel = self::APPROVAL_LEVELS[$location][$role] ?? null;

        abort_unless($expectedLevel !== null, 403, 'Tahap pengajuan ini tidak ditugaskan kepada akun Anda.');

        $currentLevel = (int) $record->current_approval_level;
        abort_unless($currentLevel === $expectedLevel, 403, 'Pengajuan ini sedang berada di tahap approval lain.');

        if ($type === 'absensi') {
            abort_unless(
                $record->status_approval === 'pending'
                    && ($record->isApprovalRequest() || $this->pendingWeekendAttendanceDay($record) !== null),
                409,
                'Pengajuan sudah diproses.'
            );
        } elseif ($type === 'scheduled-lembur') {
            abort_unless($record->status === 'pending', 409, 'Pengajuan sudah diproses.');
        } else {
            abort_unless(
                $record->status_izin === 'selesai' && $record->status_approval === 'pending',
                409,
                'Pengajuan belum siap atau sudah diproses.'
            );
        }
    }

    private function applyStageScope(Builder $query, User $approver): Builder
    {
        $role = $approver->approval_role;
        $branches = collect(self::APPROVAL_LEVELS)
            ->map(fn (array $roles, string $location) => isset($roles[$role]) ? [$location, $roles[$role]] : null)
            ->filter()
            ->values();

        return $query->where(function (Builder $stageQuery) use ($branches) {
            foreach ($branches as [$location, $level]) {
                $stageQuery->orWhere(function (Builder $branchQuery) use ($location, $level) {
                    $branchQuery->where('current_approval_level', $level)
                        ->whereHas('user', function (Builder $userQuery) use ($location) {
                            if ($location === 'produksi') {
                                $userQuery->whereRaw('LOWER(work_location) = ?', ['produksi']);
                            } else {
                                $userQuery->where(function (Builder $officeQuery) {
                                    $officeQuery->whereRaw('LOWER(work_location) != ?', ['produksi'])
                                        ->orWhereNull('work_location');
                                });
                            }
                        });
                });
            }
        });
    }

    private function formatAbsensi(Absensi $record): array
    {
        $weekendAttendanceDay = $this->pendingWeekendAttendanceDay($record);
        $requestType = $weekendAttendanceDay
            ? "Absensi Masuk Hari {$weekendAttendanceDay}"
            : ($record->submission_type ?: ($record->tipe ?: $record->status));
        $isOvertimeRequest = strtolower(trim((string) $requestType)) === 'lembur';
        $proofs = $isOvertimeRequest ? $this->storedOvertimeProofs($record) : [];

        $formatted = [
            'kind' => 'absensi',
            'id' => $record->id,
            'employee' => $record->user->name,
            'employee_id' => $record->user->id_karyawan,
            'work_location' => $record->user->work_location,
            'request_type' => $requestType,
            'status' => $record->status,
            'reason' => $weekendAttendanceDay
                ? "Absensi masuk hari {$weekendAttendanceDay}"
                : ($record->keterangan_izin_sakit ?: $record->lembur_keterangan ?: $record->keterangan_goals),
            'proof' => $isOvertimeRequest ? ($proofs[0] ?? $record->file_bukti) : $record->file_bukti,
            'check_in_at' => $record->check_in_at?->toIso8601String(),
            'check_out_at' => $record->check_out_at?->toIso8601String(),
            'end_date' => $record->end_date?->toDateString(),
            'total_days' => $record->total_days,
            'planned_checkout' => $record->jam_pulang_rencana,
            'overtime_start' => $record->lembur_start?->toIso8601String(),
            'overtime_end' => $record->lembur_end?->toIso8601String(),
            'created_at' => $record->created_at?->toIso8601String(),
            'current_approval_level' => $record->current_approval_level,
        ];

        if ($isOvertimeRequest) {
            $formatted['proofs'] = $proofs;
        }

        return $formatted;
    }

    private function pendingWeekendAttendanceDay(Absensi $record): ?string
    {
        if (
            $record->status_approval !== 'pending'
            || strtolower(trim((string) $record->status)) !== 'hadir'
            || trim((string) $record->tipe) !== ''
            || trim((string) $record->submission_type) !== ''
            || $record->parent_id !== null
            || ! $record->check_in_at
        ) {
            return null;
        }

        if ($record->check_in_at->dayOfWeek === Carbon::SATURDAY) {
            return 'Sabtu';
        }

        if ($record->check_in_at->dayOfWeek === Carbon::SUNDAY) {
            return 'Minggu';
        }

        return null;
    }

    private function storedOvertimeProofs(Absensi $record): array
    {
        $disk = Storage::disk('public');
        $proofs = [];

        foreach ([
            'foto_pulang',
            'foto_pulang_2',
            'foto_pulang_3',
            'foto_pulang_4',
            'foto_pulang_5',
            'foto_pulang_6',
        ] as $field) {
            $path = trim((string) $record->getAttribute($field));
            if ($path === '') {
                continue;
            }

            if (! $disk->exists($path)) {
                Log::warning('Approval overtime proof file is missing from public storage.', [
                    'absensi_id' => $record->id,
                    'field' => $field,
                    'stored_path' => $path,
                ]);
                continue;
            }

            $proofs[] = $disk->url($path);
        }

        return $proofs;
    }

    private function formatScheduledLembur(ScheduledLembur $record): array
    {
        return [
            'kind' => 'scheduled-lembur',
            'id' => $record->id,
            'employee' => $record->user->name,
            'employee_id' => $record->user->id_karyawan,
            'work_location' => $record->user->work_location,
            'request_type' => 'Jadwal lembur',
            'reason' => $record->keterangan,
            'proof' => $record->foto_bukti,
            'tanggal_lembur' => $record->tanggal_lembur?->toDateString(),
            'created_at' => $record->created_at?->toIso8601String(),
            'current_approval_level' => $record->current_approval_level,
        ];
    }

    private function formatIzinKeluar(IzinKeluar $record): array
    {
        return [
            'kind' => 'izin-keluar',
            'id' => $record->id,
            'employee' => $record->user->name,
            'employee_id' => $record->user->id_karyawan,
            'work_location' => $record->user->work_location,
            'request_type' => $record->tipe_izin,
            'reason' => $record->alasan_keluar,
            'proof' => $record->foto_surat,
            'waktu_keluar' => $record->waktu_keluar?->toIso8601String(),
            'waktu_kembali' => $record->waktu_kembali?->toIso8601String(),
            'created_at' => $record->created_at?->toIso8601String(),
            'current_approval_level' => $record->current_approval_level,
        ];
    }
}
