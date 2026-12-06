@php
    $periodFormErrors = $errors->any() && old('form') === 'period-new';
    $periodEditErrors = $errors->any() && old('form') === 'period-edit';
    $exceptionEditErrors = $errors->any() && old('form') === 'exception-edit';
    $importCalendarErrors = $errors->any() && old('form') === 'calendar-import';
    $suggestion = $nextPeriodSuggestion ?? ['name' => 'Ganjil '.now()->year.'/'.(now()->year + 1), 'start_date' => now()->toDateString(), 'end_date' => now()->addMonths(4)->toDateString()];
@endphp

{{-- MODAL BUKA SEMESTER BARU --}}
<x-modal name="period-new" title="Buka semester baru" width="max-w-[540px]" :show="$periodFormErrors">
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

        <x-field label="Nama semester & tahun akademik" name="name" for="period-new-name" :error-key="$periodFormErrors ? 'name' : '__ignore_pn_name'" required>
            <x-input id="period-new-name" name="name" :error-key="$periodFormErrors ? 'name' : '__ignore_pn_name'" :value="$periodFormErrors ? old('name', $suggestion['name']) : $suggestion['name']" placeholder="Contoh: Genap 2026/2027" required />
        </x-field>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <x-field label="Mulai kuliah" name="start_date" for="period-new-start" :error-key="$periodFormErrors ? 'start_date' : '__ignore_pn_start'" required>
                <x-input type="date" id="period-new-start" name="start_date" :error-key="$periodFormErrors ? 'start_date' : '__ignore_pn_start'" :value="$periodFormErrors ? old('start_date', $suggestion['start_date']) : $suggestion['start_date']" required />
            </x-field>
            <x-field label="Akhir kuliah" name="end_date" for="period-new-end" :error-key="$periodFormErrors ? 'end_date' : '__ignore_pn_end'" required>
                <x-input type="date" id="period-new-end" name="end_date" :error-key="$periodFormErrors ? 'end_date' : '__ignore_pn_end'" :value="$periodFormErrors ? old('end_date', $suggestion['end_date']) : $suggestion['end_date']" required />
            </x-field>
            <x-field label="Mulai UTS (opsional)" name="uts_start" for="period-new-uts-start" :error-key="$periodFormErrors ? 'uts_start' : '__ignore_pn_uts_start'">
                <x-input type="date" id="period-new-uts-start" name="uts_start" :error-key="$periodFormErrors ? 'uts_start' : '__ignore_pn_uts_start'" :value="$periodFormErrors ? old('uts_start') : null" />
            </x-field>
            <x-field label="Selesai UTS (opsional)" name="uts_end" for="period-new-uts-end" :error-key="$periodFormErrors ? 'uts_end' : '__ignore_pn_uts_end'">
                <x-input type="date" id="period-new-uts-end" name="uts_end" :error-key="$periodFormErrors ? 'uts_end' : '__ignore_pn_uts_end'" :value="$periodFormErrors ? old('uts_end') : null" />
            </x-field>
            <x-field label="Mulai UAS (opsional)" name="uas_start" for="period-new-uas-start" :error-key="$periodFormErrors ? 'uas_start' : '__ignore_pn_uas_start'">
                <x-input type="date" id="period-new-uas-start" name="uas_start" :error-key="$periodFormErrors ? 'uas_start' : '__ignore_pn_uas_start'" :value="$periodFormErrors ? old('uas_start') : null" />
            </x-field>
            <x-field label="Selesai UAS (opsional)" name="uas_end" for="period-new-uas-end" :error-key="$periodFormErrors ? 'uas_end' : '__ignore_pn_uas_end'">
                <x-input type="date" id="period-new-uas-end" name="uas_end" :error-key="$periodFormErrors ? 'uas_end' : '__ignore_pn_uas_end'" :value="$periodFormErrors ? old('uas_end') : null" />
            </x-field>
        </div>

        <div class="flex flex-col gap-2 rounded-control border border-border bg-page p-3 text-sm">
            <label class="flex items-start gap-2.5 cursor-pointer">
                <input type="hidden" name="copy_time_slots" value="0">
                <input type="checkbox" name="copy_time_slots" value="1" class="mt-0.5 size-4 accent-primary" @checked($periodFormErrors ? old('copy_time_slots', true) : true)>
                <span>
                    <strong class="block text-ink">Salin slot jam kuliah</strong>
                    <span class="text-xs text-muted">Menyalin jam perkuliahan (I–XI) dari semester aktif sebelumnya.</span>
                </span>
            </label>
            <label class="flex items-start gap-2.5 cursor-pointer">
                <input type="hidden" name="copy_load_targets" value="0">
                <input type="checkbox" name="copy_load_targets" value="1" class="mt-0.5 size-4 accent-primary" @checked($periodFormErrors ? old('copy_load_targets', true) : true)>
                <span>
                    <strong class="block text-ink">Salin target &amp; maksimum SKS dosen</strong>
                    <span class="text-xs text-muted">Menyalin target dan batas maksimum SKS dosen dari semester sebelumnya agar tidak perlu diisi ulang.</span>
                </span>
            </label>
            <label class="flex items-start gap-2.5 cursor-pointer">
                <input type="hidden" name="auto_generate_offerings" value="0">
                <input type="checkbox" name="auto_generate_offerings" value="1" class="mt-0.5 size-4 accent-primary" @checked($periodFormErrors ? old('auto_generate_offerings', true) : true)>
                <span>
                    <strong class="block text-ink">Generate penawaran perkuliahan otomatis (Semester 1–6)</strong>
                    <span class="text-xs text-muted">Otomatis memasangkan mata kuliah kurikulum sesuai prodi, angkatan, dan jalur kelas aktif.</span>
                </span>
            </label>
            <label class="flex items-start gap-2.5 cursor-pointer">
                <input type="hidden" name="activate_now" value="0">
                <input type="checkbox" name="activate_now" value="1" class="mt-0.5 size-4 accent-primary" @checked($periodFormErrors ? old('activate_now', true) : true)>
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

{{-- MODAL EDIT SEMESTER (AKTIF MAUPUN TERSIMPAN) --}}
<div x-data="{
         periodId: @js(old('period_id', '')),
         actionUrl: @js(old('_action_url', '')),
         name: @js(old('form') === 'period-edit' ? old('name', '') : ''),
         startDate: @js(old('form') === 'period-edit' ? old('start_date', '') : ''),
         endDate: @js(old('form') === 'period-edit' ? old('end_date', '') : ''),
         utsStart: @js(old('form') === 'period-edit' ? old('uts_start', '') : ''),
         utsEnd: @js(old('form') === 'period-edit' ? old('uts_end', '') : ''),
         uasStart: @js(old('form') === 'period-edit' ? old('uas_start', '') : ''),
         uasEnd: @js(old('form') === 'period-edit' ? old('uas_end', '') : ''),
         openEdit(detail) {
             if (!detail) return;
             this.periodId = detail.id || '';
             this.actionUrl = detail.actionUrl || '';
             this.name = detail.name || '';
             this.startDate = detail.start_date || '';
             this.endDate = detail.end_date || '';
             this.utsStart = detail.uts_start || '';
             this.utsEnd = detail.uts_end || '';
             this.uasStart = detail.uas_start || '';
             this.uasEnd = detail.uas_end || '';
             $dispatch('open-modal', 'period-edit');
         },
     }"
     x-on:period-open-edit.window="openEdit($event.detail)">
    <x-modal name="period-edit" title="Edit semester &amp; kalender" width="max-w-[540px]" :show="$periodEditErrors">
        <form method="POST" :action="actionUrl" class="flex flex-col gap-4">
            @csrf
            @method('PUT')
            <input type="hidden" name="form" value="period-edit">
            <input type="hidden" name="period_id" :value="periodId">
            <input type="hidden" name="_action_url" :value="actionUrl">

            @if ($periodEditErrors)
                <x-alert variant="danger" title="Periksa isian kalender semester">
                    <ul class="list-disc pl-4 text-xs">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </x-alert>
            @endif

            <x-field label="Nama semester &amp; tahun akademik" name="name" for="period-edit-name" :error-key="$periodEditErrors ? 'name' : '__ignore_pe_name'" required>
                <input id="period-edit-name" type="text" name="name" x-model="name" required
                       class="w-full rounded-control border border-border bg-surface px-3 py-2 text-sm text-ink focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary">
            </x-field>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <x-field label="Mulai kuliah" name="start_date" for="period-edit-start" :error-key="$periodEditErrors ? 'start_date' : '__ignore_pe_start'" required>
                    <input id="period-edit-start" type="date" name="start_date" x-model="startDate" required
                           class="w-full rounded-control border border-border bg-surface px-3 py-2 text-sm text-ink focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary">
                </x-field>
                <x-field label="Akhir kuliah" name="end_date" for="period-edit-end" :error-key="$periodEditErrors ? 'end_date' : '__ignore_pe_end'" required>
                    <input id="period-edit-end" type="date" name="end_date" x-model="endDate" required
                           class="w-full rounded-control border border-border bg-surface px-3 py-2 text-sm text-ink focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary">
                </x-field>
                <x-field label="Mulai UTS (opsional)" name="uts_start" for="period-edit-uts-start" :error-key="$periodEditErrors ? 'uts_start' : '__ignore_pe_uts_start'">
                    <input id="period-edit-uts-start" type="date" name="uts_start" x-model="utsStart"
                           class="w-full rounded-control border border-border bg-surface px-3 py-2 text-sm text-ink focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary">
                </x-field>
                <x-field label="Selesai UTS (opsional)" name="uts_end" for="period-edit-uts-end" :error-key="$periodEditErrors ? 'uts_end' : '__ignore_pe_uts_end'">
                    <input id="period-edit-uts-end" type="date" name="uts_end" x-model="utsEnd"
                           class="w-full rounded-control border border-border bg-surface px-3 py-2 text-sm text-ink focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary">
                </x-field>
                <x-field label="Mulai UAS (opsional)" name="uas_start" for="period-edit-uas-start" :error-key="$periodEditErrors ? 'uas_start' : '__ignore_pe_uas_start'">
                    <input id="period-edit-uas-start" type="date" name="uas_start" x-model="uasStart"
                           class="w-full rounded-control border border-border bg-surface px-3 py-2 text-sm text-ink focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary">
                </x-field>
                <x-field label="Selesai UAS (opsional)" name="uas_end" for="period-edit-uas-end" :error-key="$periodEditErrors ? 'uas_end' : '__ignore_pe_uas_end'">
                    <input id="period-edit-uas-end" type="date" name="uas_end" x-model="uasEnd"
                           class="w-full rounded-control border border-border bg-surface px-3 py-2 text-sm text-ink focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary">
                </x-field>
            </div>

            <div class="flex justify-end gap-3 border-t border-border pt-3">
                <x-button type="button" variant="secondary" x-on:click="$dispatch('close-modal', 'period-edit')">Batal</x-button>
                <x-button type="submit">Simpan perubahan</x-button>
            </div>
        </form>
    </x-modal>
</div>

{{-- MODAL EDIT HARI LIBUR --}}
<div x-data="{
         actionUrl: @js(old('_exception_action_url', '')),
         date: @js(old('form') === 'exception-edit' ? old('date', '') : ''),
         type: @js(old('form') === 'exception-edit' ? old('type', 'holiday') : 'holiday'),
         note: @js(old('form') === 'exception-edit' ? old('note', '') : ''),
         openEdit(detail) {
             if (!detail) return;
             this.actionUrl = detail.update_url || '';
             this.date = detail.date || '';
             this.type = detail.type || 'holiday';
             this.note = detail.note || '';
             $dispatch('open-modal', 'exception-edit');
         },
     }"
     x-on:exception-open-edit.window="openEdit($event.detail)">
    <x-modal name="exception-edit" title="Edit hari libur / pengecualian" width="max-w-[460px]" :show="$exceptionEditErrors">
        <form method="POST" :action="actionUrl" class="flex flex-col gap-4">
            @csrf
            @method('PUT')
            <input type="hidden" name="form" value="exception-edit">
            <input type="hidden" name="_exception_action_url" :value="actionUrl">

            @if ($exceptionEditErrors)
                <x-alert variant="danger" title="Periksa isian hari libur">
                    <ul class="list-disc pl-4 text-xs">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </x-alert>
            @endif

            <x-field label="Tanggal" name="date" for="exception-edit-date" :error-key="$exceptionEditErrors ? 'date' : '__ignore_ee_date'" required>
                <input id="exception-edit-date" type="date" name="date" x-model="date" required
                       class="w-full rounded-control border border-border bg-surface px-3 py-2 text-sm text-ink focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary">
            </x-field>

            <x-field label="Jenis" name="type" for="exception-edit-type" :error-key="$exceptionEditErrors ? 'type' : '__ignore_ee_type'" required>
                <select id="exception-edit-type" name="type" x-model="type"
                        class="w-full rounded-control border border-border bg-surface px-3 py-2 text-sm text-ink focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary">
                    <option value="holiday">Hari libur</option>
                    <option value="no_class">Tidak ada perkuliahan</option>
                </select>
            </x-field>

            <x-field label="Keterangan" name="note" for="exception-edit-note" :error-key="$exceptionEditErrors ? 'note' : '__ignore_ee_note'">
                <input id="exception-edit-note" type="text" name="note" x-model="note" maxlength="120" placeholder="Contoh: Hari Raya Idul Fitri"
                       class="w-full rounded-control border border-border bg-surface px-3 py-2 text-sm text-ink focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary">
            </x-field>

            <div class="flex justify-end gap-3 border-t border-border pt-3">
                <x-button type="button" variant="secondary" x-on:click="$dispatch('close-modal', 'exception-edit')">Batal</x-button>
                <x-button type="submit">Simpan perubahan</x-button>
            </div>
        </form>
    </x-modal>
</div>

{{-- MODAL KONFIRMASI HAPUS SEMESTER TERSIMPAN --}}
<div x-data="{
         name: '',
         actionUrl: '',
         openDelete(detail) {
             if (!detail) return;
             this.name = detail.name || '';
             this.actionUrl = detail.actionUrl || '';
             $dispatch('open-modal', 'period-delete');
         },
     }"
     x-on:period-open-delete.window="openDelete($event.detail)">
    <x-modal name="period-delete" title="Hapus semester tersimpan?" width="max-w-[440px]">
        <p class="text-sm text-muted">
            Semester <strong class="text-ink" x-text="name"></strong> beserta hari libur dan slot jamnya akan dihapus permanen. Tindakan ini tidak dapat dibatalkan.
        </p>
        <form method="POST" :action="actionUrl" class="mt-5 flex justify-end gap-2 border-t border-border pt-3">
            @csrf
            @method('DELETE')
            <x-button type="button" variant="secondary" x-on:click="$dispatch('close-modal', 'period-delete')">Batal</x-button>
            <x-button type="submit" variant="danger" icon="trash-2">Hapus Semester</x-button>
        </form>
    </x-modal>
</div>

{{-- MODAL IMPOR KALENDER EXCEL / CSV --}}
<x-modal name="calendar-import" title="Impor kalender akademik (Excel / CSV)" width="max-w-[520px]" :show="$importCalendarErrors">
    <form method="POST" action="{{ route('admin.academic.calendar.import') }}" enctype="multipart/form-data" class="flex flex-col gap-4">
        @csrf
        <input type="hidden" name="form" value="calendar-import">

        @if ($importCalendarErrors)
            <x-alert variant="danger" title="Gagal membaca berkas">
                <ul class="list-disc pl-4 text-xs">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </x-alert>
        @endif

        <div class="rounded-xl border border-primary/20 bg-primary-soft/50 p-3.5 text-xs text-ink">
            <p class="font-bold text-primary">Format yang didukung:</p>
            <ul class="mt-1.5 list-disc space-y-1 pl-4 text-muted">
                <li><strong>Excel (.xlsx / .xls) 2 sheet</strong>: <em>Kalender Semester</em> &amp; <em>Hari Libur</em> (sesuai hasil Ekspor atau Templat).</li>
                <li><strong>Excel / CSV 1 sheet</strong> berisi daftar hari libur (<code>Tanggal</code>, <code>Jenis</code>, <code>Keterangan</code>) — otomatis masuk ke semester aktif.</li>
            </ul>
            <div class="mt-3">
                <a href="{{ route('admin.academic.calendar.template') }}"
                   data-native
                   download
                   class="inline-flex items-center gap-1.5 rounded-control border border-primary/30 bg-surface px-3 py-1.5 text-xs font-semibold text-primary hover:bg-primary hover:text-white transition">
                    <i data-lucide="file-spreadsheet" class="size-3.5" aria-hidden="true"></i>
                    <span>Unduh Templat Excel (.xlsx)</span>
                </a>
            </div>
        </div>

        <x-field label="Pilih berkas Excel (.xlsx / .xls) atau CSV" name="file" for="calendar-import-file" :error-key="$importCalendarErrors ? 'file' : '__ignore_ci_file'" required>
            <input id="calendar-import-file" type="file" name="file" accept=".xlsx,.xls,.csv" required
                   class="w-full rounded-control border border-border bg-surface px-3 py-2 text-sm text-ink file:mr-3 file:rounded-control file:border-0 file:bg-primary-soft file:px-3 file:py-1 file:text-xs file:font-semibold file:text-primary hover:file:bg-primary hover:file:text-white cursor-pointer">
        </x-field>

        <div class="flex justify-end gap-3 border-t border-border pt-3">
            <x-button type="button" variant="secondary" x-on:click="$dispatch('close-modal', 'calendar-import')">Batal</x-button>
            <x-button type="submit" icon="upload">Impor sekarang</x-button>
        </div>
    </form>
</x-modal>
