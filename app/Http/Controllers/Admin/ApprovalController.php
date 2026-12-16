<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Absensi;
use App\Models\Notification;
use App\Models\ScheduledLembur;
use App\Models\IzinKeluar;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use App\Services\AttendanceWorkRules;
use Carbon\Carbon;

class ApprovalController extends Controller
{
    protected $workflowMap = [
    'produksi' => [1 => 'Supervisor', 2 => 'Manager', 3 => 'HRGA'],
    'office'   => [1 => 'Manager', 2 => 'HRGA'],
];

    public function index()
    {
        return redirect()->route('admin.absensi.approval.supervisor');
    }

    private $workflowTemplates = [
    'produksi' => [
        'supervisor' => 'pending',
        'manager'    => 'pending',
        'hrga'       => 'pending',
    ],
    'office' => [
        'manager' => 'pending',
        'hrga'    => 'pending',
    ],
];


    private function getSubmissions(Request $request, $type, $level, $status = 'pending')
    {
        $search = $request->input('search');

        // Query: Fetch all submissions (standard absensi AND koreksi)
        $query = Absensi::with('user')
            ->where('current_approval_level', $level);

        if ($type === 'produksi') {
            $query->whereHas('user', fn($q) => $q->whereRaw('LOWER(work_location) = ?', ['produksi']));
        } else {
            $query->whereHas('user', fn($q) => $q->where(function($sq) {
                $sq->whereRaw('LOWER(work_location) != ?', ['produksi'])
                   ->orWhereNull('work_location');
            }));
        }

        if (is_array($status)) {
            $query->whereIn('status_approval', $status);
        } else {
            $query->where('status_approval', $status);
        }

        if ($search) {
            $query->whereHas('user', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('id_karyawan', 'like', "%{$search}%");
            });
        }

        return $query->join('users', 'absensis.user_id', '=', 'users.id')
            ->select('absensis.*')
            ->orderBy('users.name', 'asc')
            ->orderBy('absensis.check_in_at', 'desc')
            ->get();
    }

    public function supervisor(Request $request)
    {
        $status = $request->input('status', 'pending');
        $produksiSupervisor = $this->getSubmissions($request, 'produksi', 1, $status);
        $scheduledLembur = ScheduledLembur::whereHas('user', function($q) {
                $q->whereRaw('LOWER(work_location) = ?', ['produksi']);
            })
            ->where('status', 'pending')
            ->where('current_approval_level', 1)
            ->with('user')
            ->orderBy('tanggal_lembur', 'asc')
            ->get();

        $izinKeluar = IzinKeluar::whereHas('user', function($q) {
                $q->whereRaw('LOWER(work_location) = ?', ['produksi']);
            })
            ->where('status_izin', 'selesai')
            ->where('status_approval', 'pending')
            ->where('current_approval_level', 1)
            ->with('user')
            ->orderBy('waktu_keluar', 'asc')
            ->get();

        return view('admin.absensi.approval.supervisor', [
            'freelanceYuli' => $produksiSupervisor,
            'submissions'   => $produksiSupervisor,
            'approverName'  => 'Supervisor',
            'approverRole'  => 'Level 1 (Produksi)',
            'scheduledLembur' => $scheduledLembur,
            'izinKeluar' => $izinKeluar,
            'currentStatus' => $status,
        ]);
    }

    public function manager(Request $request)
    {
        $status = $request->input('status', 'pending');
        $produksiManager = $this->getSubmissions($request, 'produksi', 2, $status);
        $officeManager   = $this->getSubmissions($request, 'office', 1, $status);
        $scheduledLembur = ScheduledLembur::where(function($query) {
                // Produksi Level 2
                $query->whereHas('user', function($q) {
                    $q->whereRaw('LOWER(work_location) = ?', ['produksi']);
                })->where('current_approval_level', 2);
            })->orWhere(function($query) {
                // Office Level 1
                $query->whereHas('user', function($q) {
                    $q->whereRaw('LOWER(work_location) != ?', ['produksi'])
                      ->orWhereNull('work_location');
                })->where('current_approval_level', 1);
            })
            ->where('status', 'pending')
            ->with('user')
            ->orderBy('tanggal_lembur', 'asc')
            ->get();

        $izinKeluar = IzinKeluar::where(function($outer) {
                $outer->where(function($query) {
                    // Produksi Level 2
                    $query->whereHas('user', function($q) {
                        $q->whereRaw('LOWER(work_location) = ?', ['produksi']);
                    })->where('current_approval_level', 2);
                })->orWhere(function($query) {
                    // Office Level 1
                    $query->whereHas('user', function($q) {
                        $q->whereRaw('LOWER(work_location) != ?', ['produksi'])
                          ->orWhereNull('work_location');
                    })->where('current_approval_level', 1);
                });
            })
            ->where('status_izin', 'selesai')
            ->where('status_approval', 'pending')
            ->with('user')
            ->orderBy('waktu_keluar', 'asc')
            ->get();

        return view('admin.absensi.approval.manager', [
            'freelanceManager' => $produksiManager,
            'organikManager'   => $officeManager,
            'izinKeluar' => $izinKeluar,
            'approverName'     => 'Manager',
            'approverRole'     => 'Level 2 Approval',
            'scheduledLembur' => $scheduledLembur,
            'currentStatus'    => $status, // ✅ Tambahin ini biar View tau lagi liat status apa
        ]);
    }

    public function hrga(Request $request)
    {
        $status = $request->input('status', 'pending');
        $produksiHRGA = $this->getSubmissions($request, 'produksi', 3, $status);
        $officeHRGA   = $this->getSubmissions($request, 'office', 2, $status);
        $scheduledLembur = ScheduledLembur::where(function($query) {
                // Produksi Level 3
                $query->whereHas('user', function($q) {
                    $q->whereRaw('LOWER(work_location) = ?', ['produksi']);
                })->where('current_approval_level', 3);
            })->orWhere(function($query) {
                // Office Level 2
                $query->whereHas('user', function($q) {
                    $q->whereRaw('LOWER(work_location) != ?', ['produksi'])
                      ->orWhereNull('work_location');
                })->where('current_approval_level', 2);
            })
            ->where('status', 'pending')
            ->with('user')
            ->orderBy('tanggal_lembur', 'asc')
            ->get();

        $izinKeluar = IzinKeluar::where(function($outer) {
                $outer->where(function($query) {
                    // Produksi Level 3
                    $query->whereHas('user', function($q) {
                        $q->whereRaw('LOWER(work_location) = ?', ['produksi']);
                    })->where('current_approval_level', 3);
                })->orWhere(function($query) {
                    // Office Level 2
                    $query->whereHas('user', function($q) {
                        $q->whereRaw('LOWER(work_location) != ?', ['produksi'])
                          ->orWhereNull('work_location');
                    })->where('current_approval_level', 2);
                });
            })
            ->where('status_izin', 'selesai')
            ->where('status_approval', 'pending')
            ->with('user')
            ->orderBy('waktu_keluar', 'asc')
            ->get();

        return view('admin.absensi.approval.hrga', [
            'freelanceHRGA' => $produksiHRGA,
            'organikHRGA'   => $officeHRGA,
            'approverName'  => 'HRGA',
            'approverRole'  => 'Final Approval',
            'scheduledLembur' => $scheduledLembur,
            'izinKeluar' => $izinKeluar,
            'currentStatus' => $status,
        ]);
    }

    public function handleAction(Request $request, Absensi $absensi, string $action)
    {
        if ($absensi->status_approval !== 'pending') {
            return $this->respond($request, 'error', 'Pengajuan sudah diproses sebelumnya.', 409);
        }

        $this->ensureWorkRuleSnapshot($absensi);
        $this->clearOrganicPayrollAmounts($absensi);

        $userTipe = strtolower($absensi->user->work_location ?? 'office');
        $currentLevel = $absensi->current_approval_level ?? 1;
        $workflowMap = $this->workflowMap[$userTipe] ?? $this->workflowMap['office'];
        $currentApprover = $workflowMap[$currentLevel] ?? 'Unknown';

        $approverToKey = [
            'Supervisor' => 'supervisor',
            'Manager'    => 'manager',
            'HRGA'       => 'hrga',
        ];
        $workflowKey = $approverToKey[$currentApprover] ?? strtolower(str_replace(' ', '_', $currentApprover));

        $workflowStatus = is_array($absensi->workflow_status)
            ? $absensi->workflow_status
            : (json_decode($absensi->workflow_status ?? '[]', true) ?: []);

        if(empty($workflowStatus)) {
             $workflowStatus = $this->workflowTemplates[$userTipe] ?? $this->workflowTemplates['office'];
        }

        $submissionType = $absensi->tipe ?? 'absensi';
        $isCheckoutCorrection = $absensi->tipe === 'koreksi lupa pulang'
            && in_array($absensi->submission_type, ['koreksi_lupa_pulang', 'koreksi_pulang_cepat'], true);
        $isHalfDayRequest = $absensi->submission_type === 'izin_pulang_cepat';
        $targetPageMap = [
            'lembur'  => '/lembur_detail',
            'sakit'   => '/sakit_detail',
            'izin'    => '/izin_detail',
            'absensi' => '/absensi_detail',
        ];
        $targetPage = $targetPageMap[$submissionType] ?? '/absensi';

        // =====================================================
        // 🟥 REJECT ACTION
        // =====================================================
        if ($action === 'reject') {
    $request->validate(['catatan_admin' => 'required|min:5']);
    $workflowStatus[$workflowKey] = 'rejected';
    $rejectedBy = $workflowKey;
    $resubmitLevel = $this->determineResubmitLevel($rejectedBy, $workflowStatus);
    $resetWorkflow = $this->resetWorkflowFromLevel($workflowStatus, $resubmitLevel, $userTipe);

    // ✅ CEK APAKAH INI IZIN/SAKIT (GAK ADA GAJI)
    $isLeaveType = in_array(strtolower($absensi->status ?? ''), ['izin', 'sakit']) ||
                   in_array(strtolower($absensi->tipe ?? ''), ['izin', 'sakit']);
    $isForgottenAttendanceCorrection = $absensi->tipe === 'koreksi lupa absen';
    $isNewForgottenAttendance = $absensi->tipe === 'koreksi lupa absen';

    Log::info('🔍 [REJECT] Processing rejection', [
        'id' => $absensi->id,
        'tipe' => $absensi->tipe,
        'status' => $absensi->status,
        'is_leave_type' => $isLeaveType,
    ]);

    // ✅ HITUNG GAJI BERDASARKAN TIPE
    if ($isCheckoutCorrection) {
        $finalSalary = 0;
        $baseSalary = 0;
        $latePenalty = 0;
    } elseif ($isLeaveType || $isNewForgottenAttendance) {
        $finalSalary = 0;
        $baseSalary = 0;
        $latePenalty = 0;

        Log::info('💰 [REJECT] Leave/correction type - No salary');

    } else {
        // HADIR/LEMBUR → Ada gaji pokok, tapi lembur gak masuk

        // Pastikan base_salary udah ada (kalo belum, hitung dulu)
        if ($absensi->parent_id && strtolower($absensi->tipe ?? '') === 'lembur') {
            $baseSalary = 0;
            $latePenalty = 0;
        } elseif ($absensi->base_salary === null) {
            $salaryData = \App\Models\Absensi::calculateSalary(
                $absensi->late_minutes ?? 0,
                $absensi->status,
                null, // Bukan lembur
                $absensi->is_weekend_overtime ?? false,
                $absensi->check_in_at,
                $absensi->check_out_at,
                $absensi->user->kategori_absensi,
                $absensi->catatan_admin,
                $absensi->payroll_snapshot
            );

            $baseSalary = $salaryData['base_salary'];
            $latePenalty = $salaryData['late_penalty'];

            Log::info('💰 [REJECT] Calculated base salary', [
                'base_salary' => $baseSalary,
                'late_penalty' => $latePenalty,
            ]);

        } else {
            // Udah ada, pake yang ada
            $baseSalary = $absensi->base_salary;
            $latePenalty = $absensi->late_penalty ?? 0;

            Log::info('💰 [REJECT] Using existing base salary', [
                'base_salary' => $baseSalary,
                'late_penalty' => $latePenalty,
            ]);
        }

        // FINAL SALARY = Gaji Pokok - Potongan (TANPA LEMBUR)
        $finalSalary = $baseSalary - $latePenalty;

        Log::info('💰 [REJECT] Final salary (no overtime)', [
            'final_salary' => $finalSalary,
        ]);
    }

    // ✅ UPDATE DATABASE
    $rejectionData = [
        'status_approval' => 'rejected',
        'catatan_admin' => $request->catatan_admin,
        'rejected_by' => $rejectedBy,
        'rejected_at' => now(),
        'workflow_status' => $resetWorkflow,
        'current_approval_level' => $resubmitLevel,

        // ✅ ACTIVITY LOG
        // Log penolakan absensi
        
        // ✅ RESET LEMBUR (karena lembur ditolak)
        'overtime_minutes' => 0,
        'overtime_pay'     => 0,

        // ✅ TETEP KASIH GAJI POKOK (kalo bukan izin/sakit)
        'base_salary'   => $baseSalary,
        'late_penalty'  => $latePenalty,
        'final_salary'  => $finalSalary, // ✅ Gaji pokok - potongan (tanpa lembur)
    ];
    if ($isCheckoutCorrection || $isHalfDayRequest) {
        $absensi->forceFill($rejectionData)->save();
    } else {
        $absensi->update($rejectionData);
    }

    \App\Models\ActivityLog::log('Reject Pengajuan', "Pengajuan ID: {$absensi->id} dari {$absensi->user->name}", "Alasan: {$request->catatan_admin}");

    Log::info('✅ [REJECT] Updated main record', [
        'id' => $absensi->id,
        'final_salary' => $finalSalary,
    ]);

    // ✅ UPDATE CHILDREN (kalo ada)
    if ($absensi->children()->exists()) {
        $absensi->children()->update([
            'status_approval' => 'rejected',
            'workflow_status' => $resetWorkflow,
            'current_approval_level' => $resubmitLevel,
            'rejected_by' => $rejectedBy,
            'rejected_at' => now(),
            'catatan_admin' => $request->catatan_admin,
            'approved_at' => null,
            'overtime_minutes' => 0,
            'overtime_pay' => 0,
            'base_salary' => $baseSalary,
            'late_penalty' => $latePenalty,
            'final_salary' => $finalSalary,
        ]);

        Log::info("✅ Synced REJECT status to " . $absensi->children()->count() . " child records");
    }

    // ✅ NOTIFIKASI
    $forgottenTitle = $absensi->submission_type === 'koreksi_lupa_keduanya'
        ? 'Pengajuan Lupa Absen Masuk dan Pulang'
        : 'Pengajuan Lupa Absen Masuk';
    $notificationMessage = $isForgottenAttendanceCorrection
        ? "Pengajuan koreksi absen kamu ditolak oleh $currentApprover. Alasan: " . $request->catatan_admin
        : "Pengajuan kamu ditolak oleh $currentApprover. Alasan: " . $request->catatan_admin;

    if (strtolower((string) $submissionType) === 'lembur' && $absensi->lembur_start) {
        $tanggalLembur = app()->getLocale() === 'id'
            ? $absensi->lembur_start->locale('id')->translatedFormat('d F Y')
            : $absensi->lembur_start->format('d/m/Y');
        $notificationMessage = "Pengajuan lembur tanggal {$tanggalLembur} ditolak oleh $currentApprover. Alasan: "
            . $request->catatan_admin;
    }

    Notification::create([
        'user_id' => $absensi->user_id,
        'title' => $isForgottenAttendanceCorrection
            ? $forgottenTitle . ' Ditolak'
            : "Pengajuan " . ucfirst($submissionType) . " Ditolak ❌",
        'message' => $notificationMessage,
        'type' => $isForgottenAttendanceCorrection ? 'koreksi_lupa_absen_rejected' : "{$submissionType}_rejected",
        'target_page' => $isForgottenAttendanceCorrection ? '/absensi_detail' : $targetPage,
        'target_id' => $absensi->id,
    ]);

    return $this->respond(
        $request,
        'success',
        $isCheckoutCorrection
            ? 'Koreksi jam pulang ditolak. Gaji belum dihitung sampai pengajuan diperbaiki dan disetujui.'
            : ($isHalfDayRequest
                ? 'Pengajuan setengah hari ditolak. Silakan ajukan ulang setelah memperbaiki datanya.'
                : 'Pengajuan ditolak. Gaji pokok tetap dihitung.'),
        200
    );
}

        // =====================================================
        // ✅ APPROVE ACTION
        // =====================================================
        if ($action === 'approve') {
            $maxLevel = count($workflowMap);
            $workflowStatus[$workflowKey] = 'approved';

            if ($currentLevel >= $maxLevel) {
                // FINAL APPROVAL (HRGA)

                    if ($isCheckoutCorrection) {
                        if (!$absensi->jam_pulang_rencana) {
                            return $this->respond($request, 'error', 'Jam pulang yang diajukan tidak tersedia.', 422);
                        }

                        DB::transaction(function () use ($absensi, $workflowStatus, $currentApprover) {
                            $checkIn = \Carbon\Carbon::parse($absensi->check_in_at);
                            $checkOut = $checkIn->copy()->setTimeFromTimeString($absensi->jam_pulang_rencana);
                            $salaryData = Absensi::calculateSalary(
                                $absensi->late_minutes ?? 0,
                                'hadir',
                                null,
                                Absensi::isWeekend($checkIn),
                                $checkIn,
                                $checkOut,
                                $absensi->user->kategori_absensi,
                                null,
                                $absensi->payroll_snapshot
                            );

                            $absensi->update([
                                'status' => 'hadir',
                                'tipe' => null,
                                'check_out_at' => $checkOut,
                                'status_approval' => 'approved',
                                'approved_at' => now(),
                                'workflow_status' => $workflowStatus,
                                'rejected_by' => null,
                                'rejected_at' => null,
                                'base_salary' => $salaryData['base_salary'],
                                'late_penalty' => $salaryData['late_penalty'],
                                'rounded_late_minutes' => $salaryData['rounded_late_minutes'],
                                'final_salary' => $salaryData['final_salary'],
                            ]);

                            Notification::create([
                                'user_id' => $absensi->user_id,
                                'title' => 'Koreksi Jam Pulang Disetujui',
                                'message' => "Koreksi jam pulang kamu telah disetujui oleh $currentApprover.",
                                'type' => $absensi->submission_type . '_approved',
                                'target_page' => '/absensi',
                                'target_id' => $absensi->id,
                            ]);

                            \App\Models\ActivityLog::log(
                                'Approve Koreksi Jam Pulang',
                                "Koreksi ID: {$absensi->id} dari {$absensi->user->name}",
                                "Disetujui oleh: {$currentApprover}; jam pulang: {$checkOut->format('H:i')}"
                            );
                        });

                        return $this->respond($request, 'success', 'Koreksi jam pulang berhasil disetujui.');
                    }

                    // 🆕 INTEGRASI KOREKSI ABSENSI
                    if ($absensi->tipe === 'koreksi lupa absen') {
                        $refundedDays = DB::transaction(function () use ($absensi, $workflowStatus, $currentApprover, $submissionType, $targetPage) {
                            $forgottenTitle = $absensi->submission_type === 'koreksi_lupa_keduanya'
                                ? 'Pengajuan Lupa Absen Masuk dan Pulang'
                                : 'Pengajuan Lupa Absen Masuk';
                            $updateData = [
                                'status' => 'hadir',
                                'tipe' => 'normal',
                                'status_approval' => 'approved',
                                'approved_at' => now(),
                                'workflow_status' => $workflowStatus,
                                'rejected_by' => null,
                                'rejected_at' => null,
                            ];

                            if ($absensi->user->employment_type === 'organik') {
                                $updateData['base_salary'] = 0;
                                $updateData['late_penalty'] = 0;
                                $updateData['final_salary'] = 0;
                            } else {
                                $salaryData = \App\Models\Absensi::calculateSalary(
                                    0,
                                    'hadir',
                                    'normal',
                                    \App\Models\Absensi::isWeekend($absensi->check_in_at),
                                    $absensi->check_in_at,
                                    $absensi->check_out_at,
                                    $absensi->user->employment_type,
                                    null,
                                    $absensi->payroll_snapshot
                                );
                                $updateData['base_salary'] = $salaryData['base_salary'];
                                $updateData['final_salary'] = $salaryData['final_salary'];
                            }

                            $absensi->update($updateData);
                            $refundedDays = app(\App\Services\AbsenceLeaveRefundService::class)
                                ->refundForApprovedCorrection($absensi);

                            Notification::create([
                                'user_id' => $absensi->user_id,
                                'title' => $forgottenTitle . " Disetujui ✅",
                                'message' => "Pengajuan koreksi absen kamu telah disetujui oleh $currentApprover."
                                    . ($refundedDays > 0 ? " Potongan cuti {$refundedDays} hari juga dikembalikan otomatis." : ''),
                                'type' => 'koreksi_lupa_absen_approved',
                                'target_page' => '/absensi',
                                'target_id' => $absensi->id,
                            ]);

                            \App\Models\ActivityLog::log('Approve Koreksi Final', "Koreksi ID: {$absensi->id} dari {$absensi->user->name}", "Persetujuan final oleh: {$currentApprover}");

                            return $refundedDays;
                        });
                        $message = 'Koreksi berhasil disetujui.';
                        if ($refundedDays > 0) {
                            $message .= " Potongan cuti {$refundedDays} hari dikembalikan otomatis.";
                        }

                        return $this->respond($request, 'success', $message);
                    }

                    // 🔥 FIX: CEK APAKAH INI IZIN/SAKIT (BUKAN LEMBUR/HADIR)
                    $isLeaveType = in_array(strtolower($absensi->status ?? ''), ['izin', 'sakit']) ||
                                   in_array(strtolower($absensi->tipe ?? ''), ['izin', 'sakit']);

                Log::info('🔍 [APPROVAL] Processing final approval', [
                    'id' => $absensi->id,
                    'tipe' => $absensi->tipe,
                    'status' => $absensi->status,
                    'is_leave_type' => $isLeaveType,
                    'has_children' => $absensi->children()->exists(),
                ]);

                // 🔥 FIX: JANGAN HITUNG GAJI UNTUK IZIN/SAKIT
                // 🔥 MODIFIKASI FINAL APPROVAL UNTUK IZIN/SAKIT 🔥
                if ($isLeaveType) {
                    Log::info('⏭️ [FINAL APPROVAL] Leave type processing');

                    DB::transaction(function () use ($absensi, $workflowStatus, $currentApprover, $submissionType, $targetPage) {
                        // 1. UPDATE DATA UTAMA (PARENT)
                        $updateData = [
                            'status_approval' => 'approved',
                            'approved_at' => now(),
                            'workflow_status' => $workflowStatus,
                            'rejected_by' => null,
                            'rejected_at' => null,
                            'overtime_minutes' => 0,
                            'overtime_pay' => 0,
                            'base_salary' => 0,
                            'late_penalty' => 0,
                            'final_salary' => 0,
                        ];

                        // 🆕 LOGIKA IZIN SETENGAH HARI
                        if ($absensi->jam_pulang_rencana) {
                            $checkInDate = \Carbon\Carbon::parse($absensi->check_in_at)->format('Y-m-d');
                            $checkOutDateTime = \Carbon\Carbon::parse($checkInDate . ' ' . $absensi->jam_pulang_rencana);
                            $updateData['check_out_at'] = $checkOutDateTime;
                            
                            // Hitung gaji ulang karena jam pulang berubah
                            $salaryData = \App\Models\Absensi::calculateSalary(
                                $absensi->late_minutes ?? 0,
                                'hadir', // Anggap hadir karena kerja setengah hari
                                null,
                                $absensi->is_weekend_overtime ?? false,
                                $absensi->check_in_at,
                                $checkOutDateTime,
                                $absensi->user->kategori_absensi,
                                null,
                                $absensi->payroll_snapshot
                            );
                            
                            $updateData['status'] = 'hadir'; // Ubah status jadi hadir tapi durasi kurang
                            $updateData['base_salary'] = $salaryData['base_salary'];
                            $updateData['late_penalty'] = $salaryData['late_penalty'];
                            $updateData['final_salary'] = $salaryData['final_salary'];
                        }

                        $absensi->update($updateData);

                        
$user = \App\Models\User::find($absensi->user_id);


if ($user && $absensi->parent_id === null && $absensi->hari_potong_cuti > 0) {
    $hariCuti = $absensi->hari_potong_cuti;
    
    $user->update([
        'sisa_cuti' => max(0, $user->sisa_cuti - $hariCuti),
        'total_cuti_diambil' => $user->total_cuti_diambil + $hariCuti,
    ]);
    Log::info('✅ [CUTI] Berhasil potong saldo saat approve', [
        'user' => $user->name,
        'hari_potong' => $hariCuti,
        'hari_unpaid' => $absensi->hari_unpaid,
        'sisa_cuti_sekarang' => $user->fresh()->sisa_cuti,
    ]);
} else {
    Log::info('⏭️ [CUTI] Skip potong — bukan parent atau tidak ada hari yang dipotong.');
}

                        // 3. UPDATE SEMUA ANAKNYA (CHILD RECORDS) JIKA MULTI-DAY
                        if ($absensi->children()->exists()) {
                            $absensi->children()->update([
                                'status_approval' => 'approved',
                                'workflow_status' => $workflowStatus,
                                'current_approval_level' => $absensi->current_approval_level,
                                'approved_at' => now(),
                                'rejected_by' => null,
                                'rejected_at' => null,
                                'base_salary' => 0,
                                'late_penalty' => 0,
                                'final_salary' => 0,
                            ]);
                            Log::info("✅ [SYNC] Anak record ikut di-approve");
                        }

                        // 4. KIRIM NOTIFIKASI KE USER
                        \App\Models\Notification::create([
                            'user_id' => $absensi->user_id,
                            'title' => "Pengajuan " . ucfirst($submissionType) . " Disetujui ✅",
                            'message' => "Pengajuan kamu telah disetujui penuh oleh $currentApprover.",
                            'type' => "{$submissionType}_approved",
                            'target_page' => $targetPage,
                            'target_id' => $absensi->id,
                        ]);

                        \App\Models\ActivityLog::log('Approve Pengajuan Final', "Pengajuan ID: {$absensi->id} dari {$absensi->user->name}", "Persetujuan final oleh: {$currentApprover}");
                    });

                } else {

                    $kategori = $absensi->user->kategori_absensi;

                    // Pastikan base_salary & late_penalty ada
                    if ($absensi->parent_id && strtolower($absensi->tipe ?? '') === 'lembur') {
                        $absensi->base_salary = 0;
                        $absensi->late_penalty = 0;
                        $absensi->save();
                        $absensi->refresh();
                    } elseif ($absensi->base_salary === null) {
                        $salaryData = Absensi::calculateSalary(
                            $absensi->late_minutes ?? 0, 
                            $absensi->status, 
                            $absensi->tipe,
                            false,
                            $absensi->check_in_at,
                            $absensi->check_out_at,
                            $kategori,
                            null,
                            $absensi->payroll_snapshot
                        );
                        $absensi->base_salary = $salaryData['base_salary'];
                        $absensi->late_penalty = $salaryData['late_penalty'];
                        $absensi->save();
                        $absensi->refresh();
                    }

                    $overtimeMinutes = 0;
                    $overtimePay = 0;

                    // HITUNG LEMBUR (hanya untuk tipe lembur yang punya data jam)
                    if (strtolower($absensi->tipe ?? '') === 'lembur' && $absensi->lembur_start && $absensi->lembur_end) {
                        try {
                            $overtimeData = Absensi::calculateOvertimeFromInput(
                                $absensi->lembur_start,
                                $absensi->lembur_end,
                                (bool) $absensi->lembur_rest,
                                (bool) $absensi->is_weekend_overtime,
                                $absensi->payroll_snapshot,
                                $absensi->user->kategori_absensi !== 'organik'
                            );

                            $overtimeMinutes = $overtimeData['minutes'];
                            $overtimePay = $overtimeData['pay'];

                            Log::info('✅ [OVERTIME] Calculated', [
                                'minutes' => $overtimeMinutes,
                                'pay' => $overtimePay
                            ]);

                        } catch (\Exception $e) {
                            Log::error('❌ Gagal kalkulasi lembur saat approval', [
                                'absensi_id' => $absensi->id,
                                'error' => $e->getMessage()
                            ]);
                            $overtimeMinutes = 0;
                            $overtimePay = 0;
                        }
                    }

                    // HITUNG FINAL SALARY
                    $gajiPokok = $absensi->base_salary ?? 0;
                    $potongan  = $absensi->late_penalty ?? 0;
                    $newFinalSalary = ($gajiPokok - $potongan) + $overtimePay;

                    Log::info('💰 [SALARY] Calculation', [
                        'base' => $gajiPokok,
                        'penalty' => $potongan,
                        'overtime' => $overtimePay,
                        'final' => $newFinalSalary
                    ]);

                    
                        DB::transaction(function () use ($absensi, $workflowStatus, $overtimeMinutes, $overtimePay, $newFinalSalary, $currentApprover, $submissionType, $targetPage) {

                            // 🔥 FIX: JIKA INI RECORD ANAK, UPDATE DATA KE PARENT
                            if ($absensi->parent_id) {
                                $parent = \App\Models\Absensi::find($absensi->parent_id);
                                if ($parent) {
                                    // Jika anak adalah 'telat', reset parent ke jam mulai shift.
                                    if ($absensi->tipe === 'telat') {
                                        $checkInDate = \Carbon\Carbon::parse($parent->check_in_at)->format('Y-m-d');
                                        $shiftStart = $parent->payroll_snapshot['shift']['starts_at'] ?? '08:00:00';
                                        $parent->update([
                                            'check_in_at' => $checkInDate . ' ' . $shiftStart,
                                            'late_minutes' => 0,
                                            'late_penalty' => 0,
                                            'final_salary' => $parent->base_salary + ($parent->overtime_pay ?? 0),
                                        ]);
                                    }
                                    // Jika anak adalah 'lembur', update parent's overtime
                                    if ($absensi->tipe === 'lembur') {
                                        $parent->update([
                                            'overtime_minutes' => ($parent->overtime_minutes ?? 0) + $overtimeMinutes,
                                            'overtime_pay' => ($parent->overtime_pay ?? 0) + $overtimePay,
                                            'final_salary' => ($parent->base_salary ?? 0) - ($parent->late_penalty ?? 0) + (($parent->overtime_pay ?? 0) + $overtimePay),
                                        ]);
                                    }
                                }
                            }

                            // ✅ KALAU TIPE TELAT DAN DIAPPROVE → STATUS APPROVED
                            $updateData = [
                                'status_approval' => 'approved',
                                'approved_at'     => now(),
                                'workflow_status' => $workflowStatus,
                                'rejected_by'     => null,
                                'rejected_at'     => null,
                                'overtime_minutes'=> $overtimeMinutes,
                                'overtime_pay'    => $overtimePay,
                                'final_salary'    => $newFinalSalary,
                            ];

                            if (strtolower($absensi->tipe ?? '') === 'telat') {
                                // Tipe tetap telat di child, tapi parent sudah direset
                                $updateData['tipe'] = 'telat'; 
                                
                                Log::info('✅ [TELAT APPROVED] Parent record updated', [
                                    'id' => $absensi->id,
                                    'parent_id' => $absensi->parent_id
                                ]);
                            }

                            $absensi->update($updateData);

                            Log::info('✅ [APPROVED] Attendance/Overtime record updated', [
                                'id' => $absensi->id,
                                'final_salary' => $newFinalSalary
                            ]);

                            // Notifikasi
                            Notification::create([
                                'user_id' => $absensi->user_id,
                                'title' => "Pengajuan " . ucfirst($submissionType) . " Disetujui ✅",
                                'message' => "Pengajuan kamu telah disetujui penuh oleh $currentApprover.",
                                'type' => "{$submissionType}_approved",
                                'target_page' => $targetPage,
                                'target_id' => $absensi->id,
                            ]);

                            \App\Models\ActivityLog::log('Approve Pengajuan Final', "Pengajuan ID: {$absensi->id} dari {$absensi->user->name} (Gaji Dihitung)", "Persetujuan final oleh: {$currentApprover}");
                        });
                }

            } else {
                // Belum level terakhir → lanjut ke level berikutnya
                $absensi->update([
                    'current_approval_level' => $currentLevel + 1,
                    'workflow_status' => $workflowStatus,
                ]);

                if ($absensi->children()->exists()) {
                    $absensi->children()->update([
                        'current_approval_level' => $currentLevel + 1,
                        'workflow_status' => $workflowStatus,
                    ]);

                    Log::info("✅ Synced approval level to " . $absensi->children()->count() . " child records");
                }

                \App\Models\ActivityLog::log('Approve Pengajuan (Bukan Final)', "Pengajuan ID: {$absensi->id} dari {$absensi->user->name}", "Naik level ke: " . ($currentLevel + 1));
            }

            return $this->respond($request, 'success', 'Berhasil disetujui.');
        }

        return $this->respond($request, 'error', 'Aksi tidak valid.', 422);
    }

    private function determineResubmitLevel($rejectedBy, $workflowStatus)
    {
        if (!$rejectedBy || !$workflowStatus) return 1;
        $levelMap = [
            'supervisor' => 1, 'mas_yuli' => 1,
            'manager' => 2, 'mas_nu' => 2,
            'hrga' => 3, 'mba_nadya' => 3,
        ];
        $rejectorLower = strtolower(trim($rejectedBy));
        foreach ($levelMap as $key => $level) {
            if (strpos($rejectorLower, $key) !== false) {
                return $level;
            }
        }
        return 1;
    }

    private function resetWorkflowFromLevel($workflow, $startLevel, $employment)
    {
        $employment = strtolower($employment);
        if ($employment === 'produksi') {
    $roleToLevel = [
        'supervisor' => 1,
        'manager' => 2,
        'hrga' => 3,
    ];
} else {
    $roleToLevel = [
        'manager' => 1,
        'hrga' => 2,
    ];
}
        $resetWorkflow = [];
        foreach ($roleToLevel as $role => $level) {
            if ($level >= $startLevel) {
                $resetWorkflow[$role] = 'pending';
            } else {
                $resetWorkflow[$role] = $workflow[$role] ?? 'approved';
            }
        }
        return $resetWorkflow;
    }

    public function handleScheduledLemburAction(Request $request, $id, $action)
    {
        $record = ScheduledLembur::with('user')->findOrFail($id);

        if ($action === 'approve') {
            $userBranch = strtolower($record->user->work_location ?? 'office');
            $maxLevel = ($userBranch === 'produksi') ? 3 : 2;

            if ($record->current_approval_level < $maxLevel) {
                // Naik level
                $record->increment('current_approval_level');
                \App\Models\ActivityLog::log('Approve Jadwal Lembur (Bukan Final)', "Jadwal ID: {$record->id} dari {$record->user->name}", "Naik level");
                return $this->respond($request, 'success', 'Lembur terjadwal berhasil di-approve dan lanjut ke level berikutnya.');
            } else {
                // Final Approve
                $record->update(['status' => 'approved']);
                
                $tanggal = \Carbon\Carbon::parse($record->tanggal_lembur)->translatedFormat('d F Y');
                \App\Models\Notification::create([
                    'user_id'     => $record->user_id,
                    'title'       => 'Lembur Terjadwal Disetujui ✅',
                    'message'     => "Lembur terjadwal kamu pada $tanggal telah disetujui sepenuhnya.",
                    'type'        => 'scheduled_lembur_approved',
                    'target_page' => '/jadwal_lembur',
                    'target_id'   => $record->id,
                ]);
                
                \App\Models\ActivityLog::log('Approve Jadwal Lembur Final', "Jadwal ID: {$record->id} dari {$record->user->name}", "Persetujuan Final");
                return $this->respond($request, 'success', 'Lembur terjadwal berhasil disetujui sepenuhnya.');
            }
        }

        if ($action === 'reject') {
            $request->validate(['catatan_admin' => 'required|min:5']);
            $record->update(['status' => 'rejected']);
            $tanggal = \Carbon\Carbon::parse($record->tanggal_lembur)->translatedFormat('d F Y');
            \App\Models\Notification::create([
                'user_id'     => $record->user_id,
                'title'       => 'Lembur Terjadwal Ditolak ❌',
                'message'     => "Lembur terjadwal kamu pada $tanggal ditolak. Alasan: {$request->catatan_admin}",
                'type'        => 'scheduled_lembur_rejected',
                'target_page' => '/jadwal_lembur',
                'target_id'   => $record->id,
            ]);
            
            \App\Models\ActivityLog::log('Reject Jadwal Lembur', "Jadwal ID: {$record->id} dari {$record->user->name}", "Alasan: {$request->catatan_admin}");
            return $this->respond($request, 'success', 'Lembur terjadwal berhasil ditolak.');
        }

        return $this->respond($request, 'error', 'Aksi tidak valid.', 422);
    }
    public function handleIzinKeluarAction(Request $request, $id, $action)
    {
        $record = IzinKeluar::with('user')->findOrFail($id);

        if ($action === 'approve') {
            $userBranch = strtolower($record->user->work_location ?? 'office');
            $maxLevel = ($userBranch === 'produksi') ? 3 : 2;

            if ($record->current_approval_level < $maxLevel) {
                // Naik level, belum final
                $record->increment('current_approval_level');
                \App\Models\ActivityLog::log('Approve Izin Keluar (Bukan Final)', "Izin ID: {$record->id} dari {$record->user->name}", "Naik level");
                return $this->respond($request, 'success', 'Izin Keluar berhasil di-approve dan lanjut ke level berikutnya.');
            } else {
                // Final approve
                $record->update([
                    'status_approval' => 'approved',
                    'approved_by' => auth()->id(),
                    'approved_at' => now(),
                ]);

                \App\Models\Notification::create([
                    'user_id'     => $record->user_id,
                    'title'       => 'Izin Keluar Disetujui ✅',
                    'message'     => 'Izin Keluar kamu telah disetujui sepenuhnya, gaji hari ini tetap dibayar penuh.',
                    'type'        => 'izin_keluar_approved',
                    'target_page' => '/izin-keluar',
                    'target_id'   => $record->id,
                ]);

                \App\Models\ActivityLog::log('Approve Izin Keluar Final', "Izin ID: {$record->id} dari {$record->user->name}", "Persetujuan Final");
                return $this->respond($request, 'success', 'Izin Keluar berhasil disetujui sepenuhnya.');
            }
        }

        if ($action === 'reject') {
            $request->validate(['catatan_admin' => 'required|min:5']);

            $record->update([
                'status_approval' => 'rejected',
                'approved_by' => auth()->id(),
                'approved_at' => now(),
            ]);

            // Potong gaji pokok sehari penuh (overtime tetap aman)
            $absensi = Absensi::where('user_id', $record->user_id)
                ->whereDate('check_in_at', \Carbon\Carbon::parse($record->waktu_keluar)->toDateString())
                ->first();

            if ($absensi) {
                $absensi->update([
                    'base_salary' => 0,
                    'late_penalty' => 0,
                    'final_salary' => 0,
                ]);
            }

            \App\Models\Notification::create([
                'user_id'     => $record->user_id,
                'title'       => 'Izin Keluar Ditolak ❌',
                'message'     => "Izin Keluar kamu ditolak. Gaji hari ini tidak dibayar. Alasan: {$request->catatan_admin}",
                'type'        => 'izin_keluar_rejected',
                'target_page' => '/izin-keluar',
                'target_id'   => $record->id,
            ]);

            \App\Models\ActivityLog::log('Reject Izin Keluar', "Izin ID: {$record->id} dari {$record->user->name}", "Alasan: {$request->catatan_admin}, gaji hari itu dinolkan");
            return $this->respond($request, 'success', 'Izin Keluar berhasil ditolak, gaji hari itu tidak dibayar.');
        }

        return $this->respond($request, 'error', 'Aksi tidak valid.', 422);
    }

    public function handleBulkAction(Request $request)
    {
        $ids = $request->input('ids', []);
        
        if (empty($ids)) {
            return back()->with('error', 'Tidak ada data yang dipilih.');
        }

        $count = 0;
        $refundedDays = 0;
        foreach ($ids as $id) {
            $absensi = Absensi::find($id);
            if ($absensi && $absensi->status_approval === 'pending') {
                // Gunakan logic yang sama dengan handleAction
                // Untuk mempermudah, kita panggil logic approval di sini
                // Kita asumsikan action adalah 'approve' karena tombolnya 'Approve Terpilih'
                
                $refundedDays += $this->approveSingleRecord($absensi);
                $count++;
            }
        }

        $message = "Berhasil menyetujui {$count} pengajuan sekaligus.";
        if ($refundedDays > 0) {
            $message .= " Potongan cuti {$refundedDays} hari dikembalikan otomatis.";
        }

        return back()->with('success', $message);
    }

    private function approveSingleRecord(Absensi $absensi): int
    {
        $this->ensureWorkRuleSnapshot($absensi);
        $this->clearOrganicPayrollAmounts($absensi);

        $userTipe = strtolower($absensi->user->work_location ?? 'office');
        $currentLevel = $absensi->current_approval_level ?? 1;
        $workflowMap = $this->workflowMap[$userTipe] ?? $this->workflowMap['office'];
        $currentApprover = $workflowMap[$currentLevel] ?? 'Unknown';
        $maxLevel = count($workflowMap);

        $approverToKey = [
            'Supervisor' => 'supervisor',
            'Manager'    => 'manager',
            'HRGA'       => 'hrga',
        ];
        $workflowKey = $approverToKey[$currentApprover] ?? strtolower(str_replace(' ', '_', $currentApprover));

        $workflowStatus = is_array($absensi->workflow_status)
            ? $absensi->workflow_status
            : (json_decode($absensi->workflow_status ?? '[]', true) ?: []);

        if(empty($workflowStatus)) {
             $workflowStatus = $this->workflowTemplates[$userTipe] ?? $this->workflowTemplates['office'];
        }

        $workflowStatus[$workflowKey] = 'approved';
        $submissionType = $absensi->tipe ?? 'absensi';
        $targetPageMap = [
            'lembur'  => '/lembur_detail',
            'sakit'   => '/sakit_detail',
            'izin'    => '/izin_detail',
            'absensi' => '/absensi_detail',
        ];
        $targetPage = $targetPageMap[$submissionType] ?? '/absensi';

        if ($currentLevel >= $maxLevel) {
            // FINAL APPROVAL
            $isLeaveType = in_array(strtolower($absensi->status ?? ''), ['izin', 'sakit']) ||
                           in_array(strtolower($absensi->tipe ?? ''), ['izin', 'sakit']);

            if ($absensi->tipe === 'koreksi lupa absen') {
                $refundedDays = DB::transaction(function () use ($absensi, $workflowStatus, $currentApprover) {
                    $forgottenTitle = $absensi->submission_type === 'koreksi_lupa_keduanya'
                        ? 'Pengajuan Lupa Absen Masuk dan Pulang'
                        : 'Pengajuan Lupa Absen Masuk';
                    $updateData = [
                        'status' => 'hadir',
                        'tipe' => 'normal',
                        'status_approval' => 'approved',
                        'approved_at' => now(),
                        'workflow_status' => $workflowStatus,
                        'rejected_by' => null,
                        'rejected_at' => null,
                    ];

                    if ($absensi->user->employment_type === 'organik') {
                        $updateData['base_salary'] = 0;
                        $updateData['final_salary'] = 0;
                    } else {
                        $salaryData = Absensi::calculateSalary(
                            0,
                            'hadir',
                            'normal',
                            Absensi::isWeekend($absensi->check_in_at),
                            $absensi->check_in_at,
                            $absensi->check_out_at,
                            $absensi->user->employment_type,
                            null,
                            $absensi->payroll_snapshot
                        );
                        $updateData['base_salary'] = $salaryData['base_salary'];
                        $updateData['final_salary'] = $salaryData['final_salary'];
                    }

                    $absensi->update($updateData);
                    $refundedDays = app(\App\Services\AbsenceLeaveRefundService::class)
                        ->refundForApprovedCorrection($absensi);

                    Notification::create([
                        'user_id' => $absensi->user_id,
                        'title' => $forgottenTitle . ' Disetujui ✅',
                        'message' => "Pengajuan koreksi absen kamu telah disetujui oleh $currentApprover."
                            . ($refundedDays > 0 ? " Potongan cuti {$refundedDays} hari juga dikembalikan otomatis." : ''),
                        'type' => 'koreksi_lupa_absen_approved',
                        'target_page' => '/absensi',
                        'target_id' => $absensi->id,
                    ]);

                    \App\Models\ActivityLog::log(
                        'Approve Koreksi Final (Bulk)',
                        "Koreksi ID: {$absensi->id} dari {$absensi->user->name}",
                        "Persetujuan final oleh: {$currentApprover}"
                    );

                    return $refundedDays;
                });
                return $refundedDays;
            } elseif ($isLeaveType) {
                DB::transaction(function () use ($absensi, $workflowStatus, $currentApprover, $submissionType, $targetPage) {
                    // Cek jika izin pulang cepat
                    $updateData = [
                        'status_approval' => 'approved',
                        'approved_at' => now(),
                        'workflow_status' => $workflowStatus,
                        'rejected_by' => null,
                        'rejected_at' => null,
                        'overtime_minutes' => 0,
                        'overtime_pay' => 0,
                    ];

                    if ($absensi->submission_type === 'izin_pulang_cepat' && $absensi->jam_pulang_rencana) {
                        $checkIn = \Carbon\Carbon::parse($absensi->check_in_at);
                        $checkOut = \Carbon\Carbon::parse($absensi->check_in_at)->setTimeFromTimeString($absensi->jam_pulang_rencana);
                        
                        $updateData['check_out_at'] = $checkOut;
                        
                        $isWeekend = \App\Models\Absensi::isWeekend($checkIn);
                        $kategori = $absensi->user->kategori_absensi ?? 'organik';
                        $lateMinutes = $absensi->late_minutes ?? 0;
                        
                        $salaryData = \App\Models\Absensi::calculateSalary(
                            $lateMinutes,
                            'hadir',
                            null,
                            $isWeekend,
                            $checkIn,
                            $checkOut,
                            $kategori,
                            null,
                            $absensi->payroll_snapshot
                        );
                        
                        $updateData['base_salary'] = $salaryData['base_salary'];
                        $updateData['late_penalty'] = $salaryData['late_penalty'];
                        $updateData['final_salary'] = $salaryData['final_salary'];
                    } else {
                        $updateData['base_salary'] = 0;
                        $updateData['late_penalty'] = 0;
                        $updateData['final_salary'] = 0;
                    }

                    $absensi->update($updateData);

                    $user = \App\Models\User::find($absensi->user_id);
                    if ($user && $absensi->parent_id === null && $absensi->hari_potong_cuti > 0) { 
                        $hariCuti = $absensi->hari_potong_cuti;
                        $user->update([
                            'sisa_cuti' => $user->sisa_cuti - $hariCuti,
                            'total_cuti_diambil' => $user->total_cuti_diambil + $hariCuti,
                        ]);
                        Log::info('✅ [CUTI] Berhasil potong saldo (bulk approval)', [
                            'user' => $user->name,
                            'submission_type' => $absensi->submission_type,
                            'hari' => $hariCuti
                        ]);
                    }

                    if ($absensi->children()->exists()) {
                        $absensi->children()->update([
                            'status_approval' => 'approved',
                            'workflow_status' => $workflowStatus,
                            'current_approval_level' => $absensi->current_approval_level,
                            'approved_at' => now(),
                            'rejected_by' => null,
                            'rejected_at' => null,
                            'base_salary' => 0,
                            'late_penalty' => 0,
                            'final_salary' => 0,
                        ]);
                    }

                    Notification::create([
                        'user_id' => $absensi->user_id,
                        'title' => "Pengajuan " . ucfirst($submissionType) . " Disetujui ✅",
                        'message' => "Pengajuan kamu telah disetujui penuh oleh $currentApprover.",
                        'type' => "{$submissionType}_approved",
                        'target_page' => $targetPage,
                        'target_id' => $absensi->id,
                    ]);

                    \App\Models\ActivityLog::log('Approve Pengajuan Final (Bulk)', "Pengajuan ID: {$absensi->id}", "Persetujuan final oleh: {$currentApprover}");
                });
            } else {
                // HADIR/LEMBUR
                $kategori = $absensi->user->kategori_absensi;

                if ($absensi->parent_id && strtolower($absensi->tipe ?? '') === 'lembur') {
                    $absensi->base_salary = 0;
                    $absensi->late_penalty = 0;
                    $absensi->save();
                    $absensi->refresh();
                } elseif ($absensi->base_salary === null) {
                    $salaryData = Absensi::calculateSalary(
                        $absensi->late_minutes ?? 0,
                        $absensi->status,
                        $absensi->tipe,
                        false,
                        $absensi->check_in_at,
                        $absensi->check_out_at,
                        $kategori,
                        null,
                        $absensi->payroll_snapshot
                    );
                    $absensi->base_salary = $salaryData['base_salary'];
                    $absensi->late_penalty = $salaryData['late_penalty'];
                    $absensi->save();
                    $absensi->refresh();
                }

                $overtimePay = 0;
                $overtimeMinutes = 0;
                if (strtolower($absensi->tipe ?? '') === 'lembur' && $absensi->lembur_start && $absensi->lembur_end) {
                    $overtimeData = Absensi::calculateOvertimeFromInput(
                        $absensi->lembur_start,
                        $absensi->lembur_end,
                        (bool) $absensi->lembur_rest,
                        (bool) $absensi->is_weekend_overtime,
                        $absensi->payroll_snapshot,
                        $absensi->user->kategori_absensi !== 'organik'
                    );
                    $overtimeMinutes = $overtimeData['minutes'];
                    $overtimePay = $overtimeData['pay'];
                }

                $gajiPokok = $absensi->base_salary ?? 0;
                $potongan  = $absensi->late_penalty ?? 0;
                $newFinalSalary = ($gajiPokok - $potongan) + $overtimePay;

                DB::transaction(function () use ($absensi, $workflowStatus, $overtimeMinutes, $overtimePay, $newFinalSalary, $currentApprover, $submissionType, $targetPage) {
                    $updateData = [
                        'status_approval' => 'approved',
                        'approved_at'     => now(),
                        'workflow_status' => $workflowStatus,
                        'rejected_by'     => null,
                        'rejected_at'     => null,
                        'overtime_minutes'=> $overtimeMinutes,
                        'overtime_pay'    => $overtimePay,
                        'final_salary'    => $newFinalSalary,
                    ];

                    if (strtolower($absensi->tipe ?? '') === 'telat') {
                        $checkInDate = \Carbon\Carbon::parse($absensi->check_in_at)->format('Y-m-d');
                        $shiftStart = $absensi->payroll_snapshot['shift']['starts_at'] ?? '08:00:00';
                        $updateData['check_in_at']  = $checkInDate . ' ' . $shiftStart;
                        $updateData['late_minutes'] = 0;
                        $updateData['rounded_late_minutes'] = 0;
                        $updateData['late_penalty'] = 0;
                        $updateData['tipe']         = null;
                        $updateData['final_salary'] = $absensi->base_salary ?? $newFinalSalary;
                    }

                    $absensi->update($updateData);

                    Notification::create([
                        'user_id' => $absensi->user_id,
                        'title' => "Pengajuan " . ucfirst($submissionType) . " Disetujui ✅",
                        'message' => "Pengajuan kamu telah disetujui penuh oleh $currentApprover.",
                        'type' => "{$submissionType}_approved",
                        'target_page' => $targetPage,
                        'target_id' => $absensi->id,
                    ]);

                    \App\Models\ActivityLog::log('Approve Pengajuan Final (Bulk)', "Pengajuan ID: {$absensi->id}", "Persetujuan final oleh: {$currentApprover}");
                });
            }
        } else {
            // BUKAN FINAL
            $absensi->update([
                'current_approval_level' => $currentLevel + 1,
                'workflow_status' => $workflowStatus,
            ]);

            if ($absensi->children()->exists()) {
                $absensi->children()->update([
                    'current_approval_level' => $currentLevel + 1,
                    'workflow_status' => $workflowStatus,
                ]);
            }

            \App\Models\ActivityLog::log('Approve Pengajuan (Bulk)', "Pengajuan ID: {$absensi->id}", "Naik level ke: " . ($currentLevel + 1));
        }

        return 0;
    }

    private function ensureWorkRuleSnapshot(Absensi $absensi): void
    {
        if ($absensi->payroll_snapshot || !$absensi->check_in_at || !$absensi->user) {
            return;
        }

        $configuration = app(AttendanceWorkRules::class)->forEmployee(
            $absensi->user,
            Carbon::parse($absensi->check_in_at)->startOfDay(),
            $absensi
        );

        if ($configuration['snapshot']) {
            $absensi->fill(app(AttendanceWorkRules::class)->attendanceAttributes($configuration));
            $absensi->save();
        }
    }

    private function clearOrganicPayrollAmounts(Absensi $absensi): void
    {
        if ($absensi->user->kategori_absensi !== 'organik') {
            return;
        }

        $amounts = [
            'base_salary' => 0,
            'late_penalty' => 0,
            'final_salary' => 0,
            'overtime_pay' => 0,
        ];
        $absensi->forceFill($amounts)->save();

        if ($absensi->parent_id) {
            Absensi::query()
                ->whereKey($absensi->parent_id)
                ->update($amounts);
        }
    }

    private function respond(Request $request, string $key, string $message, int $status = 200)
    {
        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'message' => $message,
                'status' => $key,
            ], $status);
        }

        return back()->with($key, $message);
    }
}
