<?php

namespace App\Services;

use App\Models\Absensi;
use App\Models\IzinKeluar;
use App\Models\Notification;
use App\Models\ScheduledLembur;
use App\Models\User;

class ApprovalRequestNotificationService
{
    private const APPROVAL_ROLES = [
        'produksi' => [
            1 => 'supervisor',
            2 => 'manager',
            3 => 'hrga',
        ],
        'office' => [
            1 => 'manager',
            2 => 'hrga',
        ],
    ];

    public function notifyCurrentApprover(Absensi|ScheduledLembur|IzinKeluar $record): void
    {
        if (!$this->isAwaitingApproval($record)) {
            return;
        }

        $record->loadMissing('user');
        $employee = $record->user;

        if (!$employee) {
            return;
        }

        $location = strtolower((string) ($employee->work_location ?: 'office'));
        $location = $location === 'produksi' ? 'produksi' : 'office';
        $level = max(1, (int) $record->current_approval_level);
        $approvalRole = self::APPROVAL_ROLES[$location][$level] ?? null;

        if (!$approvalRole) {
            return;
        }

        $approver = User::query()->where('approval_role', $approvalRole)->first();

        if (!$approver) {
            return;
        }

        Notification::create([
            'user_id' => $approver->id,
            'title' => 'Ada pengajuan baru',
            'message' => "{$employee->name} mengajukan {$this->requestLabel($record)}. Silakan cek menu Approval.",
            'type' => 'approval_request_received',
            'target_page' => '/approvals',
            'target_id' => $record->id,
        ]);
    }

    private function isAwaitingApproval(Absensi|ScheduledLembur|IzinKeluar $record): bool
    {
        if ($record instanceof Absensi) {
            return $record->status_approval === 'pending' && $record->isApprovalRequest();
        }

        if ($record instanceof ScheduledLembur) {
            return $record->status === 'pending';
        }

        return $record->status_izin === 'selesai' && $record->status_approval === 'pending';
    }

    private function requestLabel(Absensi|ScheduledLembur|IzinKeluar $record): string
    {
        if ($record instanceof ScheduledLembur) {
            return 'lembur terjadwal';
        }

        if ($record instanceof IzinKeluar) {
            return 'izin keluar';
        }

        $type = strtolower(trim((string) (
            $record->submission_type ?: $record->tipe ?: $record->status ?: 'absensi'
        )));

        $labels = [
            'sakit' => 'izin sakit',
            'izin' => 'izin',
            'lembur' => 'lembur',
            'telat' => 'keterangan terlambat',
            'cuti_tahunan' => 'cuti tahunan',
            'koreksi_lupa_keduanya' => 'koreksi absen masuk dan pulang',
            'koreksi_lupa_pulang' => 'koreksi absen pulang',
            'koreksi_pulang_cepat' => 'koreksi pulang cepat',
        ];

        return $labels[$type] ?? str_replace('_', ' ', $type);
    }
}
