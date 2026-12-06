@php
    $offeringFormErrors = $errors->any() && in_array(old('form'), ['offering-new', 'offering-bulk'], true);
    $offeringCopyErrors = $errors->any() && old('form') === 'offering-copy';
    $allCoursesForModal = $allCoursesList ?? collect();
    $activeClassesForModal = $activeClassesList ?? collect();
    $offeringProgramsForModal = $activeClassesForModal->pluck('study_program')
        ->filter()
        ->map(fn (?string $program): string => \App\Models\Academic\ClassGroup::shortProgram($program))
        ->unique()
        ->sort()
        ->values();
    $offeringCohortsForModal = $activeClassesForModal->pluck('cohort_year')->filter()->unique()->sortDesc()->values();
    $autoPreview = $autoOfferingPreview ?? null;
    $autoPreviewWithoutElectives = $autoOfferingPreviewWithoutElectives ?? $autoPreview;
    $sourcePeriodsList = $sourcePeriods ?? collect();
    $oldCourseIds = array_map('intval', (array) old('course_ids', []));
    $oldClassIds = array_map('intval', (array) old('class_group_ids', []));
@endphp

<x-modal name="offering-new" title="Tambah penawaran perkuliahan (massal)" width="max-w-[720px]" :show="$offeringFormErrors">
    <div x-data="{
        courseQuery: '',
        courseSemester: '',
        classProdi: '',
        classCohort: '',
        selectedCourses: @js($oldCourseIds),
        selectedClasses: @js($oldClassIds),
        matchesCourse(text, sem) {
            const q = this.courseQuery.trim().toLowerCase();
            if (q && !text.includes(q)) return false;
            if (this.courseSemester && String(sem) !== String(this.courseSemester)) return false;
            return true;
        },
        matchesClass(prodi, cohort) {
            if (this.classProdi && prodi !== this.classProdi) return false;
            if (this.classCohort && String(cohort) !== String(this.classCohort)) return false;
            return true;
        },
        selectVisibleCourses(select) {
            const visible = Array.from(this.$el.querySelectorAll('[data-course-item]'))
                .filter((el) => el.style.display !== 'none')
                .map((el) => Number(el.dataset.courseId));
            this.selectedCourses = select
                ? Array.from(new Set([...this.selectedCourses.map(Number), ...visible]))
                : this.selectedCourses.map(Number).filter((id) => !visible.includes(id));
        },
        selectVisibleClasses(select) {
            const visible = Array.from(this.$el.querySelectorAll('[data-class-item]'))
                .filter((el) => el.style.display !== 'none')
                .map((el) => Number(el.dataset.classId));
            this.selectedClasses = select
                ? Array.from(new Set([...this.selectedClasses.map(Number), ...visible]))
                : this.selectedClasses.map(Number).filter((id) => !visible.includes(id));
        },
    }">
        <form method="POST" action="{{ route('admin.academic.offerings.store') }}" class="flex flex-col gap-4">
            @csrf
            <input type="hidden" name="form" value="offering-bulk">
            <input type="hidden" name="period_id" value="{{ $period?->id }}">

            @if ($offeringFormErrors)
                <x-alert variant="danger" title="Gagal menambah penawaran">
                    <ul class="list-disc pl-4 text-xs">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </x-alert>
            @endif

            <p class="text-xs text-muted">
                Centang beberapa kelas dan beberapa mata kuliah sekaligus (mis. untuk kelas mengulang atau mata kuliah pilihan). Kombinasi yang sudah ada otomatis dilewati.
            </p>

            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                {{-- Kolom Kelas --}}
                <div class="flex flex-col gap-2 rounded-control border border-border bg-page p-3">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-xs font-semibold text-ink">1. Pilih Kelas (<span x-text="selectedClasses.length"></span>)</span>
                        <div class="flex items-center gap-2 text-[11px]">
                            <button type="button" x-on:click="selectVisibleClasses(true)" class="font-semibold text-primary hover:underline cursor-pointer">Pilih tampil</button>
                            <button type="button" x-on:click="selectVisibleClasses(false)" class="text-muted hover:text-ink cursor-pointer">Kosongkan</button>
                        </div>
                    </div>
                    <div class="grid grid-cols-2 gap-1.5">
                        <select x-model="classProdi" aria-label="Filter prodi kelas" class="rounded-control border border-border bg-surface px-2 py-1 text-xs text-ink">
                            <option value="">Semua Prodi</option>
                            @foreach ($offeringProgramsForModal as $prog)
                                <option value="{{ $prog }}">{{ $prog }}</option>
                            @endforeach
                        </select>
                        <select x-model="classCohort" aria-label="Filter angkatan kelas" class="rounded-control border border-border bg-surface px-2 py-1 text-xs text-ink">
                            <option value="">Semua Angkatan</option>
                            @foreach ($offeringCohortsForModal as $cohort)
                                <option value="{{ $cohort }}">Angkatan {{ $cohort }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="max-h-56 overflow-y-auto divide-y divide-border rounded-control border border-border bg-surface">
                        @foreach ($activeClassesForModal as $cls)
                            <label data-class-item
                                   data-class-id="{{ $cls->id }}"
                                   x-show="matchesClass(@js(\App\Models\Academic\ClassGroup::shortProgram($cls->study_program)), @js((string) ($cls->cohort_year ?? '')))"
                                   class="flex items-center gap-2 px-2.5 py-1.5 text-xs hover:bg-page cursor-pointer">
                                <input type="checkbox" name="class_group_ids[]" value="{{ $cls->id }}" x-model.number="selectedClasses" class="size-3.5 accent-primary rounded">
                                <span class="font-medium text-ink">{{ $cls->name }}</span>
                            </label>
                        @endforeach
                    </div>
                </div>

                {{-- Kolom Mata Kuliah --}}
                <div class="flex flex-col gap-2 rounded-control border border-border bg-page p-3">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-xs font-semibold text-ink">2. Pilih Mata Kuliah (<span x-text="selectedCourses.length"></span>)</span>
                        <div class="flex items-center gap-2 text-[11px]">
                            <button type="button" x-on:click="selectVisibleCourses(true)" class="font-semibold text-primary hover:underline cursor-pointer">Pilih tampil</button>
                            <button type="button" x-on:click="selectVisibleCourses(false)" class="text-muted hover:text-ink cursor-pointer">Kosongkan</button>
                        </div>
                    </div>
                    <div class="grid grid-cols-[1fr_110px] gap-1.5">
                        <input type="search" x-model="courseQuery" placeholder="Cari kode / nama MK..." class="rounded-control border border-border bg-surface px-2.5 py-1 text-xs text-ink">
                        <select x-model="courseSemester" aria-label="Filter semester mata kuliah" class="rounded-control border border-border bg-surface px-2 py-1 text-xs text-ink">
                            <option value="">Semua Smt</option>
                            @for ($s = 1; $s <= 8; $s++)
                                <option value="{{ $s }}">Smt {{ $s }}</option>
                            @endfor
                        </select>
                    </div>
                    <div class="max-h-56 overflow-y-auto divide-y divide-border rounded-control border border-border bg-surface">
                        @foreach ($allCoursesForModal as $course)
                            <label data-course-item
                                   data-course-id="{{ $course->id }}"
                                   x-show="matchesCourse(@js(mb_strtolower($course->code.' '.$course->name)), @js((string) ($course->semester ?? '')))"
                                   class="flex items-start gap-2 px-2.5 py-1.5 text-xs hover:bg-page cursor-pointer">
                                <input type="checkbox" name="course_ids[]" value="{{ $course->id }}" x-model.number="selectedCourses" class="mt-0.5 size-3.5 accent-primary rounded">
                                <span class="min-w-0">
                                    <span class="font-medium text-ink block truncate">{{ $course->name }}</span>
                                    <span class="font-mono text-[11px] text-muted">{{ $course->code }} · {{ $course->sks }} SKS{{ $course->semester ? ' · Smt '.$course->semester : '' }}</span>
                                </span>
                            </label>
                        @endforeach
                    </div>
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-border pt-3">
                <span class="text-xs text-muted">
                    Total kombinasi dipilih: <strong class="text-ink" x-text="selectedClasses.length * selectedCourses.length"></strong> penawaran
                </span>
                <div class="flex items-center gap-2">
                    <x-button type="button" variant="secondary" x-on:click="$dispatch('close-modal', 'offering-new')">Batal</x-button>
                    <x-button type="submit" x-bind:disabled="selectedClasses.length === 0 || selectedCourses.length === 0">Simpan penawaran</x-button>
                </div>
            </div>
        </form>
    </div>
</x-modal>

<x-modal name="offering-auto-generate" title="Generate penawaran otomatis" width="max-w-[580px]" :show="$offeringCopyErrors">
    <div x-data="{
            mode: @js($offeringCopyErrors ? 'copy' : 'curriculum'),
            includeElectives: true,
            previewWithElectives: @js($autoPreview),
            previewWithoutElectives: @js($autoPreviewWithoutElectives),
            get activePreview() {
                return this.includeElectives ? this.previewWithElectives : this.previewWithoutElectives;
            },
        }"
        class="flex flex-col gap-4">
        <div class="inline-flex rounded-control border border-border bg-page p-0.5 text-xs font-semibold">
            <button type="button"
                    x-on:click="mode = 'curriculum'"
                    :class="mode === 'curriculum' ? 'bg-surface text-ink shadow-2xs' : 'text-muted hover:text-ink'"
                    class="flex-1 rounded-[6px] px-3 py-1.5 transition cursor-pointer">
                Dari Paket Kurikulum (Smt 1–6)
            </button>
            <button type="button"
                    x-on:click="mode = 'copy'"
                    :class="mode === 'copy' ? 'bg-surface text-ink shadow-2xs' : 'text-muted hover:text-ink'"
                    class="flex-1 rounded-[6px] px-3 py-1.5 transition cursor-pointer">
                Salin dari Semester Lain
            </button>
        </div>

        <form x-show="mode === 'curriculum'" method="POST" action="{{ route('admin.academic.offerings.generate') }}" class="flex flex-col gap-4">
            @csrf
            @if ($autoPreview !== null)
                <div class="rounded-control border border-border bg-page p-3 text-xs flex flex-col gap-2" x-show="activePreview">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="font-semibold text-ink" x-text="'Pratinjau ' + (activePreview?.term_label ?? '')">Pratinjau {{ $autoPreview['term_label'] }}</span>
                        <span class="text-muted" x-text="'Target semester: ' + ((activePreview?.target_semesters?.length ? activePreview.target_semesters.join(', ') : '—'))">Target semester: {{ implode(', ', $autoPreview['target_semesters']) ?: '—' }}</span>
                    </div>
                    <p class="text-muted">
                        Ditemukan <strong class="text-ink" x-text="activePreview?.new_count ?? 0">{{ $autoPreview['new_count'] }}</strong> penawaran baru untuk <strong class="text-ink" x-text="activePreview?.classes_covered ?? 0">{{ $autoPreview['classes_covered'] }}</strong> kelas aktif
                        (<span x-text="activePreview?.existing_count ?? 0">{{ $autoPreview['existing_count'] }}</span> sudah tercatat sebelumnya).
                    </p>
                    <div x-show="activePreview && activePreview.by_semester && activePreview.by_semester.length > 0" class="max-h-40 overflow-y-auto divide-y divide-border rounded-control border border-border bg-surface">
                        <template x-for="bucket in (activePreview?.by_semester || [])" :key="bucket.semester + '-' + bucket.prodi">
                            <div class="flex items-center justify-between gap-2 px-3 py-1.5">
                                <span class="font-medium text-ink" x-text="'Smt ' + bucket.semester + ' · ' + bucket.prodi"></span>
                                <span class="text-muted" x-text="bucket.classes_count + ' kelas × ' + bucket.courses_count + ' MK (' + bucket.new_count + ' baru)'"></span>
                            </div>
                        </template>
                    </div>
                </div>
            @endif

            <label class="flex items-start gap-2.5 text-xs sm:text-sm cursor-pointer">
                <input type="hidden" name="include_electives" value="0">
                <input type="checkbox" name="include_electives" value="1" x-model="includeElectives" class="mt-0.5 size-4 accent-primary">
                <span>
                    <strong class="block text-ink">Sertakan kelas Pilihan (Semester 5 & 6)</strong>
                    <span class="text-xs text-muted">Kelas bertipe Pilihan (mis. PTIK Pilihan A, TEKOM Pilihan A) ikut diisi paket MK pilihannya.</span>
                </span>
            </label>

            <div class="flex justify-end gap-3 border-t border-border pt-3">
                <x-button type="button" variant="secondary" x-on:click="$dispatch('close-modal', 'offering-auto-generate')">Batal</x-button>
                <x-button type="submit">
                    <span x-text="'Generate Otomatis (' + (activePreview?.new_count ?? 0) + ')'">Generate Otomatis ({{ $autoPreview['new_count'] ?? 0 }})</span>
                </x-button>
            </div>
        </form>

        <form x-show="mode === 'copy'" x-cloak method="POST" action="{{ route('admin.academic.offerings.copy') }}" class="flex flex-col gap-4">
            @csrf
            <input type="hidden" name="form" value="offering-copy">

            @if ($offeringCopyErrors)
                <x-alert variant="danger" title="Gagal menyalin penawaran">
                    <ul class="list-disc pl-4 text-xs">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </x-alert>
            @endif

            @if ($sourcePeriodsList->isEmpty())
                <p class="rounded-control border border-border bg-page p-3 text-xs text-muted">
                    Belum ada semester lain tersimpan di database untuk disalin. Gunakan tab <strong>Paket Kurikulum</strong> di sebelah kiri atau buka semester baru saat pergantian periode.
                </p>
                <div class="flex justify-end border-t border-border pt-3">
                    <x-button type="button" variant="secondary" x-on:click="$dispatch('close-modal', 'offering-auto-generate')">Tutup</x-button>
                </div>
            @else
                <x-field label="Semester sumber" name="source_period_id" for="copy-source-period" :error-key="$offeringCopyErrors ? 'source_period_id' : '__ignore_copy_source'" required>
                    <x-select id="copy-source-period"
                              name="source_period_id"
                              :error-key="$offeringCopyErrors ? 'source_period_id' : '__ignore_copy_source'"
                              :options="$sourcePeriodsList->mapWithKeys(fn ($p) => [$p->id => $p->name.' ('.$p->course_offerings_count.' penawaran)'])"
                              placeholder="Pilih semester sumber"
                              required />
                </x-field>

                <label class="flex items-start gap-2.5 text-xs sm:text-sm cursor-pointer">
                    <input type="hidden" name="shift_cohort" value="0">
                    <input type="checkbox" name="shift_cohort" value="1" @checked($offeringCopyErrors ? old('shift_cohort', true) : true) class="mt-0.5 size-4 accent-primary">
                    <span>
                        <strong class="block text-ink">Geser tahun angkatan kelas otomatis</strong>
                        <span class="text-xs text-muted">Cocok untuk menyalin Ganjil tahun lalu ke Ganjil tahun ini (mis. PTIK A 2026 &rarr; PTIK A 2027).</span>
                    </span>
                </label>

                <label class="flex items-start gap-2.5 text-xs sm:text-sm cursor-pointer">
                    <input type="hidden" name="copy_lecturers" value="0">
                    <input type="checkbox" name="copy_lecturers" value="1" @checked($offeringCopyErrors ? old('copy_lecturers', false) : false) class="mt-0.5 size-4 accent-primary">
                    <span>
                        <strong class="block text-ink">Ikut salin tim pengajar awal (maks. 2 dosen)</strong>
                        <span class="text-xs text-muted">Menyalin pengampu &amp; mitra pertama agar Pembagian SKS lebih cepat dirapikan.</span>
                    </span>
                </label>

                <div class="flex justify-end gap-3 border-t border-border pt-3">
                    <x-button type="button" variant="secondary" x-on:click="$dispatch('close-modal', 'offering-auto-generate')">Batal</x-button>
                    <x-button type="submit">Salin Penawaran</x-button>
                </div>
            @endif
        </form>
    </div>
</x-modal>
