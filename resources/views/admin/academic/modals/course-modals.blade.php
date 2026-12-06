@php
    $courseFormErrors = $errors->any() && in_array(old('form'), ['course-new', 'course-edit'], true);
    $normalizedOldProgram = $courseFormErrors
        ? (\App\Models\Academic\ClassGroup::normalizedProgram(is_string(old('study_program')) ? old('study_program') : null) ?? '')
        : '';
    $courseProdiOptions = [
        'Pendidikan Teknik Informatika dan Komputer' => 'PTIK',
        'Teknik Komputer' => 'Teknik Komputer',
    ];
    foreach (($courses ?? collect())->pluck('study_program')->filter() as $rawProgram) {
        $normalized = \App\Models\Academic\ClassGroup::normalizedProgram((string) $rawProgram);
        if ($normalized !== null && ! array_key_exists($normalized, $courseProdiOptions)) {
            $courseProdiOptions[$normalized] = $normalized;
        }
    }
    if ($normalizedOldProgram !== '' && ! array_key_exists($normalizedOldProgram, $courseProdiOptions)) {
        $courseProdiOptions[$normalizedOldProgram] = $normalizedOldProgram;
    }

    $initialCourseForm = [
        'id' => $courseFormErrors && old('form') === 'course-edit' ? old('course_id') : null,
        'code' => $courseFormErrors ? (string) old('code', '') : '',
        'sks' => $courseFormErrors ? (string) old('sks', 3) : '3',
        'name' => $courseFormErrors ? (string) old('name', '') : '',
        'curriculum' => $courseFormErrors ? (string) old('curriculum', '') : '',
        'study_program' => $normalizedOldProgram,
        'semester' => $courseFormErrors ? (string) old('semester', '') : '',
        'track' => $courseFormErrors ? (string) old('track', 'regular') : 'regular',
    ];
@endphp

<div
    x-data="{
        course: @js($initialCourseForm),
        storeUrl: @js(route('admin.academic.courses.store')),
        updateUrlTemplate: @js(route('admin.academic.courses.update', '__COURSE__')),
        normalizeProgram(val) {
            if (!val) return '';
            const trimmed = String(val).trim();
            const upper = trimmed.toUpperCase();
            if (upper === 'PTIK' || upper === 'PENDIDIKAN TEKNIK INFORMATIKA DAN KOMPUTER') {
                return 'Pendidikan Teknik Informatika dan Komputer';
            }
            if (upper === 'TEKOM' || upper === 'TEKNIK KOMPUTER') {
                return 'Teknik Komputer';
            }
            return trimmed;
        },
        get isEdit() {
            return Boolean(this.course && this.course.id);
        },
        get formAction() {
            return this.isEdit
                ? this.updateUrlTemplate.replace('__COURSE__', this.course.id)
                : this.storeUrl;
        },
        openForm(data) {
            if (data && data.id) {
                this.course = {
                    id: data.id,
                    code: data.code ?? '',
                    sks: data.sks ?? 3,
                    name: data.name ?? '',
                    curriculum: data.curriculum ?? '',
                    study_program: this.normalizeProgram(data.study_program),
                    semester: data.semester ? String(data.semester) : '',
                    track: data.track ?? 'regular',
                };
            } else {
                this.course = {
                    id: null,
                    code: '',
                    sks: 3,
                    name: '',
                    curriculum: '',
                    study_program: '',
                    semester: '',
                    track: 'regular',
                };
            }
            this.$dispatch('open-modal', 'course-form');
        },
    }"
    x-on:course-open-form.window="openForm($event.detail)"
>
    <x-modal name="course-form" title="Kelola Mata Kuliah" width="max-w-[520px]" :show="$courseFormErrors">
        <form method="POST" :action="formAction" class="flex flex-col gap-4">
            @csrf
            <template x-if="isEdit">
                <input type="hidden" name="_method" value="PUT">
            </template>
            <input type="hidden" name="form" :value="isEdit ? 'course-edit' : 'course-new'">
            <input type="hidden" name="course_id" :value="course.id || ''">

            <div class="flex items-center justify-between rounded-control border border-border bg-page/60 px-3 py-2 text-xs">
                <span class="font-semibold text-ink" x-text="isEdit ? 'Mengedit mata kuliah: ' + (course.name || '—') : 'Menambahkan mata kuliah baru'"></span>
                <span class="rounded-full px-2 py-0.5 text-[11px] font-semibold"
                      :class="isEdit ? 'bg-primary-soft text-primary' : 'bg-success-soft text-success'"
                      x-text="isEdit ? 'Mode Edit' : 'MK Baru'"></span>
            </div>

            @if ($courseFormErrors)
                <x-alert variant="danger" title="Periksa kembali data mata kuliah">
                    <ul class="list-disc pl-4 text-xs">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </x-alert>
            @endif

            <div class="grid grid-cols-1 sm:grid-cols-[1fr_110px] gap-3">
                <x-field label="Kode MK" name="code" for="course-form-code" required>
                    <x-input id="course-form-code" name="code" x-model="course.code" placeholder="Contoh: TKM2301" required />
                </x-field>
                <x-field label="SKS" name="sks" for="course-form-sks" required>
                    <x-input type="number" id="course-form-sks" name="sks" x-model="course.sks" min="1" max="8" required />
                </x-field>
            </div>

            <x-field label="Nama mata kuliah" name="name" for="course-form-name" required>
                <x-input id="course-form-name" name="name" x-model="course.name" placeholder="Contoh: Pemrograman Web" required />
            </x-field>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 border-t border-border pt-3">
                <x-field label="Program studi paket" name="study_program" for="course-form-prodi">
                    <x-select id="course-form-prodi"
                              name="study_program"
                              x-model="course.study_program"
                              :options="$courseProdiOptions"
                              placeholder="Umum / Semua Prodi" />
                </x-field>
                <x-field label="Semester paket" name="semester" for="course-form-semester">
                    <x-select id="course-form-semester"
                              name="semester"
                              x-model="course.semester"
                              :options="collect(range(1, 8))->mapWithKeys(fn ($s) => [(string) $s => 'Semester '.$s])"
                              placeholder="Tidak dipaketkan" />
                </x-field>
                <x-field label="Jalur / kategori" name="track" for="course-form-track">
                    <x-select id="course-form-track"
                              name="track"
                              x-model="course.track"
                              :options="\App\Models\Academic\Course::TRACKS" />
                </x-field>
                <x-field label="Tahun kurikulum" name="curriculum" for="course-form-curriculum">
                    <x-input id="course-form-curriculum" name="curriculum" x-model="course.curriculum" placeholder="Mis. 2025 atau 2021" />
                </x-field>
            </div>

            <div class="flex justify-end gap-3 pt-2 border-t border-border">
                <x-button type="button" variant="secondary" x-on:click="$dispatch('close-modal', 'course-form')">Batal</x-button>
                <x-button type="submit"><span x-text="isEdit ? 'Simpan Perubahan' : 'Tambah Mata Kuliah'"></span></x-button>
            </div>
        </form>
    </x-modal>
</div>
