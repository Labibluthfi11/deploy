<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasFactory, Notifiable, HasApiTokens;

    
    protected $fillable = [
        'name',
        'email',
        'password',
        'profile_photo_path',
        'id_karyawan',
        'departemen',
        'employment_type',
        'work_location',
        'role',
        'approval_role',
        'sisa_cuti',           
        'total_cuti_diambil',  
        'tahun_cuti',
        'is_active',
        'employment_ended_at',
        'employment_end_snapshot',
        
    ];

    
    protected $guarded = [
        'is_admin',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'employment_end_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean', 
            'is_active' => 'boolean',
            'employment_ended_at' => 'date',
            'employment_end_snapshot' => 'array',
        ];
    }

public function resetCutiTahunan(): void
{
    $tahunSekarang = (int) date('Y');
    if ((int) $this->tahun_cuti !== $tahunSekarang) {
        $this->update([
            'sisa_cuti' => 12,
            'total_cuti_diambil' => 0,
            'tahun_cuti' => $tahunSekarang,
        ]);
    }
}

public static function cutiYangMemotong(): array
{
    return ['cuti_tahunan', 'cuti_haji', 'cuti_umroh'];
}
    
    public function absensis()
    {
        return $this->hasMany(Absensi::class);
    }

    public function deviceTokens(): HasMany
    {
        return $this->hasMany(UserDeviceToken::class);
    }

    public function workAssignments(): HasMany
    {
        return $this->hasMany(EmployeeWorkAssignment::class);
    }

    public function placements(): HasMany
    {
        return $this->hasMany(EmployeePlacement::class);
    }

    public function currentPlacement(): HasOne
    {
        return $this->hasOne(EmployeePlacement::class)->whereNull('ended_at');
    }

    public function shiftOverrides(): HasMany
    {
        return $this->hasMany(EmployeeShiftOverride::class);
    }

    public function isSuperAdmin(): bool
    {
        return in_array($this->role, ['super_admin', 'manager', 'supervisor', 'hrga']);
    }

    public function isAdminOnly(): bool
    {
        return $this->role === 'admin';
    }

    public function isAnyAdmin(): bool
    {
        return in_array($this->role, ['super_admin', 'admin', 'manager', 'supervisor', 'hrga']);
    }

    public function canManageApprovalAssignments(): bool
    {
        return $this->role === 'super_admin'
            || in_array($this->approval_role, ['supervisor', 'manager', 'hrga'], true)
            || in_array($this->role, ['supervisor', 'manager', 'hrga'], true);
    }

    /**
     * Get employee category for attendance logic.
     * Centralized logic to replace repetitive checks in Controllers.
     */
    public function getKategoriAbsensiAttribute(): string
    {
        $idKaryawan = strtoupper($this->id_karyawan ?? '');
        $empType = strtolower($this->employment_type ?? '');

        if ($empType === 'organik') {
            return 'organik';
        }

        // Order is important: check prefixes first
        if (strpos($idKaryawan, 'CS-AMB') === 0 || $empType === 'borongan') {
            return 'borongan';
        }
        
        if (strpos($idKaryawan, 'MG-AMB') === 0 || $empType === 'magang') {
            return 'magang';
        }
        
        if (strpos($idKaryawan, 'AMB') === 0 || $empType === 'freelance') {
            return 'freelance';
        }

        return 'organik';
    }
}