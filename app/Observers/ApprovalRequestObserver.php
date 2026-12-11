<?php

namespace App\Observers;

use App\Models\Absensi;
use App\Models\IzinKeluar;
use App\Models\ScheduledLembur;
use App\Services\ApprovalRequestNotificationService;

class ApprovalRequestObserver
{
    public function __construct(
        private readonly ApprovalRequestNotificationService $notificationService
    ) {}

    public function created(Absensi|ScheduledLembur|IzinKeluar $record): void
    {
        $this->notificationService->notifyCurrentApprover($record);
    }

    public function updated(Absensi|ScheduledLembur|IzinKeluar $record): void
    {
        $watchedAttributes = match (true) {
            $record instanceof Absensi => ['status_approval', 'current_approval_level'],
            $record instanceof ScheduledLembur => ['status', 'current_approval_level'],
            default => ['status_izin', 'status_approval', 'current_approval_level'],
        };

        if ($record->wasChanged($watchedAttributes)) {
            $this->notificationService->notifyCurrentApprover($record);
        }
    }
}
