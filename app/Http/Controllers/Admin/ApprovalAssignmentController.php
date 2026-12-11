<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ApprovalAssignmentController extends Controller
{
    private const APPROVAL_ROLES = ['supervisor', 'manager', 'hrga'];

    private const EXCLUDED_USER_ROLES = ['supervisor', 'manager', 'hrga', 'admin', 'super_admin', 'pkl'];

    public function index(Request $request): View
    {
        $this->ensureCanManageAssignments($request);

        return view('admin.approval-assignments.index', [
            'employees' => $this->eligibleEmployees()->orderBy('name')->get(),
            'assignments' => User::query()
                ->whereIn('approval_role', self::APPROVAL_ROLES)
                ->get(['id', 'name', 'approval_role'])
                ->keyBy('approval_role'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->ensureCanManageAssignments($request);

        $data = $request->validate([
            'approvers' => ['required', 'array:supervisor,manager,hrga'],
            'approvers.supervisor' => ['nullable', 'integer', 'exists:users,id'],
            'approvers.manager' => ['nullable', 'integer', 'exists:users,id'],
            'approvers.hrga' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $selectedIds = array_values(array_filter($data['approvers'], fn ($id) => $id !== null && $id !== ''));
        if (count($selectedIds) !== count(array_unique($selectedIds))) {
            throw ValidationException::withMessages([
                'approvers' => 'Satu akun hanya boleh memegang satu tugas approval.',
            ]);
        }

        $eligibleCount = $this->eligibleEmployees()
            ->whereIn('id', $selectedIds)
            ->count();

        if ($eligibleCount !== count($selectedIds)) {
            throw ValidationException::withMessages([
                'approvers' => 'Pilih akun karyawan aktif yang bukan akun admin atau approver lama.',
            ]);
        }

        DB::transaction(function () use ($data) {
            User::query()
                ->whereIn('approval_role', self::APPROVAL_ROLES)
                ->lockForUpdate()
                ->get(['id']);

            User::query()
                ->whereIn('approval_role', self::APPROVAL_ROLES)
                ->update(['approval_role' => null]);

            foreach (self::APPROVAL_ROLES as $role) {
                $userId = $data['approvers'][$role] ?? null;

                if ($userId !== null && $userId !== '') {
                    User::query()->whereKey($userId)->update(['approval_role' => $role]);
                }
            }
        });

        return back()->with('status', 'Penugasan approver berhasil diperbarui.');
    }

    private function eligibleEmployees()
    {
        return User::query()
            ->where('is_active', true)
            ->where(function ($query) {
                $query->whereNull('is_admin')->orWhere('is_admin', false);
            })
            ->whereNotIn('role', self::EXCLUDED_USER_ROLES);
    }

    private function ensureCanManageAssignments(Request $request): void
    {
        abort_unless($request->user()?->canManageApprovalAssignments(), 403);
    }
}
