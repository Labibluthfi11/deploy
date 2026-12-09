<form
    method="POST"
    action="{{ route('admin.manpower.employees.end-employment', $employee) }}"
    class="flex items-center gap-2"
    data-preserve-scroll
    data-confirm="Akhiri masa kerja {{ $employee->name }}? Akun akan dinonaktifkan, akses dicabut, dan riwayat tetap disimpan."
    data-confirm-title="Akhiri masa kerja?"
    data-confirm-button="Ya, akhiri"
>
    @csrf
    @method('PUT')
    <input
        type="date"
        name="employment_ended_at"
        value="{{ old('employment_ended_at', now('Asia/Jakarta')->toDateString()) }}"
        max="{{ now('Asia/Jakarta')->toDateString() }}"
        required
        aria-label="Tanggal terakhir bekerja {{ $employee->name }}"
        class="w-36 rounded-lg border-slate-200 py-2 text-xs text-slate-700 focus:border-rose-500 focus:ring-rose-500 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-200"
    >
    <button
        type="submit"
        class="shrink-0 rounded-lg border border-rose-200 px-3 py-2 text-xs font-semibold text-rose-700 transition hover:bg-rose-50 dark:border-rose-900 dark:text-rose-300 dark:hover:bg-rose-950/40"
    >
        Akhiri
    </button>
</form>
