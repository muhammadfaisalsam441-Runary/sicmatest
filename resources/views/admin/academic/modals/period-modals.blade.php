@php
    $periodFormErrors = $errors->any() && old('form') === 'period-new';
    $suggestion = $nextPeriodSuggestion ?? ['name' => 'Ganjil '.now()->year.'/'.(now()->year + 1), 'start_date' => now()->toDateString(), 'end_date' => now()->addMonths(4)->toDateString()];
@endphp

<x-modal name="period-new" title="Buka semester baru" width="max-w-[520px]" :show="$periodFormErrors">
    <form method="POST" action="{{ route('admin.academic.periods.store') }}" class="flex flex-col gap-4">
        @csrf
        <input type="hidden" name="form" value="period-new">

        @if ($periodFormErrors)
            <x-alert variant="danger" title="Periksa isian semester baru">
                <ul class="list-disc pl-4 text-xs">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </x-alert>
        @endif

        <x-field label="Nama semester & tahun akademik" name="name" for="period-new-name" required>
            <x-input id="period-new-name" name="name" :value="old('name', $suggestion['name'])" placeholder="Contoh: Genap 2026/2027" required />
        </x-field>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <x-field label="Mulai kuliah" name="start_date" for="period-new-start" required>
                <x-input type="date" id="period-new-start" name="start_date" :value="old('start_date', $suggestion['start_date'])" required />
            </x-field>
            <x-field label="Akhir kuliah" name="end_date" for="period-new-end" required>
                <x-input type="date" id="period-new-end" name="end_date" :value="old('end_date', $suggestion['end_date'])" required />
            </x-field>
            <x-field label="Mulai UTS (opsional)" name="uts_start" for="period-new-uts-start">
                <x-input type="date" id="period-new-uts-start" name="uts_start" :value="old('uts_start')" />
            </x-field>
            <x-field label="Selesai UTS (opsional)" name="uts_end" for="period-new-uts-end">
                <x-input type="date" id="period-new-uts-end" name="uts_end" :value="old('uts_end')" />
            </x-field>
        </div>

        <div class="flex flex-col gap-2 rounded-control border border-border bg-page p-3 text-sm">
            <label class="flex items-start gap-2.5 cursor-pointer">
                <input type="hidden" name="copy_time_slots" value="0">
                <input type="checkbox" name="copy_time_slots" value="1" class="mt-0.5 size-4 accent-primary" @checked(old('copy_time_slots', true))>
                <span>
                    <strong class="block text-ink">Salin slot jam kuliah</strong>
                    <span class="text-xs text-muted">Menyalin jam perkuliahan (I–XI) dari semester aktif sebelumnya.</span>
                </span>
            </label>
            <label class="flex items-start gap-2.5 cursor-pointer">
                <input type="hidden" name="auto_generate_offerings" value="0">
                <input type="checkbox" name="auto_generate_offerings" value="1" class="mt-0.5 size-4 accent-primary" @checked(old('auto_generate_offerings', true))>
                <span>
                    <strong class="block text-ink">Generate penawaran perkuliahan otomatis (Semester 1–6)</strong>
                    <span class="text-xs text-muted">Otomatis memasangkan mata kuliah kurikulum sesuai prodi, angkatan, dan jalur kelas aktif.</span>
                </span>
            </label>
            <label class="flex items-start gap-2.5 cursor-pointer">
                <input type="hidden" name="activate_now" value="0">
                <input type="checkbox" name="activate_now" value="1" class="mt-0.5 size-4 accent-primary" @checked(old('activate_now', true))>
                <span>
                    <strong class="block text-ink">Langsung jadikan semester aktif</strong>
                    <span class="text-xs text-muted">Semester sebelumnya tetap tersimpan dan bisa diaktifkan kembali kapan saja.</span>
                </span>
            </label>
        </div>

        <div class="flex justify-end gap-3 border-t border-border pt-3">
            <x-button type="button" variant="secondary" x-on:click="$dispatch('close-modal', 'period-new')">Batal</x-button>
            <x-button type="submit">Buka semester</x-button>
        </div>
    </form>
</x-modal>
