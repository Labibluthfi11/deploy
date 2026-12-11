<x-app-layout>
    <x-slot name="header">
        <div>
            <h1 class="text-xl font-bold text-gray-900 dark:text-white">Penugasan Approver</h1>
            <p class="text-sm text-gray-500 dark:text-gray-400">Pilih satu akun karyawan untuk tiap tahap approval.</p>
        </div>
    </x-slot>

    <div class="mx-auto max-w-4xl space-y-6 p-4 sm:p-6">
        @if (session('status'))
            <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-800 dark:bg-emerald-900/30 dark:text-emerald-200">
                {{ session('status') }}
            </div>
        @endif

        @if ($errors->any())
            <div class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800 dark:border-rose-800 dark:bg-rose-900/30 dark:text-rose-200">
                <ul class="list-disc space-y-1 pl-5">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="rounded-2xl border border-indigo-200 bg-indigo-50 p-4 text-sm leading-6 text-indigo-900 dark:border-indigo-900 dark:bg-indigo-950/40 dark:text-indigo-100">
            Akun yang dipilih tetap bisa menggunakan fitur pegawai dan absensi. Tugas approval disimpan terpisah dari role akun. Satu akun hanya boleh memegang satu tugas, dan satu tahap hanya memiliki satu approver.
        </div>

        <form method="POST" action="{{ route('admin.approval-assignments.update') }}" class="space-y-4">
            @csrf
            @method('PUT')

            @foreach (['supervisor' => 'Supervisor', 'manager' => 'Manager', 'hrga' => 'HRGA'] as $role => $label)
                @php
                    $currentAssignee = $assignments->get($role);
                    $fieldValue = old("approvers.{$role}", $currentAssignee?->id);
                @endphp
                <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-700 dark:bg-slate-800">
                    <label for="approver-{{ $role }}" class="block text-sm font-bold text-slate-900 dark:text-white">
                        Approver {{ $label }}
                    </label>
                    <select
                        id="approver-{{ $role }}"
                        name="approvers[{{ $role }}]"
                        class="mt-2 block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500 dark:border-slate-600 dark:bg-slate-900 dark:text-white"
                    >
                        <option value="">Belum ditugaskan</option>
                        @foreach ($employees as $employee)
                            <option value="{{ $employee->id }}" @selected((string) $fieldValue === (string) $employee->id)>
                                {{ $employee->name }} · {{ $employee->id_karyawan ?? 'Tanpa ID karyawan' }}
                            </option>
                        @endforeach
                    </select>
                    @if ($currentAssignee)
                        <p class="mt-2 text-xs text-slate-500 dark:text-slate-400">
                            Saat ini: {{ $currentAssignee->name }}
                        </p>
                    @endif
                </section>
            @endforeach

            <div class="flex justify-end">
                <button type="submit" class="rounded-lg bg-indigo-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-indigo-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2">
                    Simpan Penugasan
                </button>
            </div>
        </form>
    </div>
</x-app-layout>
