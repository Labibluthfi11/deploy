<?php

namespace App\Services;

use App\Models\Absensi;
use App\Models\ActivityLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class AbsenceLeaveRefundService
{
    public function refundForApprovedCorrection(Absensi $attendance): int
    {
        if (!$attendance->check_in_at) {
            return 0;
        }

        $absenceDate = Carbon::parse($attendance->check_in_at)->toDateString();

        return $this->refund(
            $attendance->user_id,
            $absenceDate,
            null,
            true,
            'approved_forgotten_attendance',
            $attendance->id,
        );
    }

    public function refundFromAdmin(int $userId, int $deductionId, bool $balanceAlreadyRestored): int
    {
        return $this->refund(
            $userId,
            null,
            $deductionId,
            !$balanceAlreadyRestored,
            $balanceAlreadyRestored
                ? 'manual_balance_already_restored'
                : 'manual_forgotten_attendance_refund',
            null,
        );
    }

    private function refund(
        int $userId,
        ?string $absenceDate,
        ?int $deductionId,
        bool $restoreBalance,
        string $refundReason,
        ?int $attendanceId,
    ): int {
        return DB::transaction(function () use (
            $userId,
            $absenceDate,
            $deductionId,
            $restoreBalance,
            $refundReason,
            $attendanceId
        ) {
            $user = User::query()
                ->lockForUpdate()
                ->findOrFail($userId);

            $deductionQuery = DB::table('absence_leave_deductions')
                ->where('user_id', $user->id);

            if ($deductionId !== null) {
                $deductionQuery->where('id', $deductionId);
            } else {
                $deductionQuery->whereDate('absence_date', $absenceDate);
            }

            $deduction = $deductionQuery->lockForUpdate()->first();

            if (
                !$deduction
                || $deduction->reason !== 'absent'
                || (int) $deduction->deducted_days < 1
                || $deduction->refunded_at !== null
            ) {
                return 0;
            }

            $deductionYear = Carbon::parse($deduction->absence_date)->year;
            if ((int) $user->tahun_cuti !== $deductionYear) {
                ActivityLog::log(
                    'Refund Cuti Ditunda',
                    "Karyawan: {$user->name} (ID: {$user->id})",
                    [
                        'alasan' => 'Tahun saldo cuti berbeda dengan tahun potongan.',
                        'tanggal_absen' => $deduction->absence_date,
                        'tahun_saldo' => $user->tahun_cuti,
                        'tahun_potongan' => $deductionYear,
                        'absensi_id' => $attendanceId,
                    ],
                );

                return 0;
            }

            $days = (int) $deduction->deducted_days;
            $balanceBefore = max(0, (int) $user->sisa_cuti);
            $usedBefore = max(0, (int) $user->total_cuti_diambil);
            $refundedAt = now();

            $markedRefunded = DB::table('absence_leave_deductions')
                ->where('id', $deduction->id)
                ->whereNull('refunded_at')
                ->update([
                    'refunded_at' => $refundedAt,
                    'refunded_by' => auth()->id(),
                    'refund_attendance_id' => $attendanceId,
                    'refund_reason' => $refundReason,
                    'updated_at' => $refundedAt,
                ]);

            if ($markedRefunded !== 1) {
                return 0;
            }

            $balanceAfter = $restoreBalance ? $balanceBefore + $days : $balanceBefore;
            $usedAfter = max(0, $usedBefore - $days);

            $user->update(array_merge(
                ['total_cuti_diambil' => $usedAfter],
                $restoreBalance ? ['sisa_cuti' => $balanceAfter] : [],
            ));

            ActivityLog::log(
                'Refund Potongan Cuti Lupa Absen',
                "Karyawan: {$user->name} (ID: {$user->id})",
                [
                    'tanggal_absen' => $deduction->absence_date,
                    'jumlah_hari' => $days,
                    'saldo_ditambahkan' => $restoreBalance,
                    'saldo_sebelum' => $balanceBefore,
                    'saldo_sesudah' => $balanceAfter,
                    'terpakai_sebelum' => $usedBefore,
                    'terpakai_sesudah' => $usedAfter,
                    'absensi_id' => $attendanceId,
                ],
            );

            return $days;
        });
    }
}
