@use('App\Support\Wita')

@php
    $periodsList = $allPeriods ?? collect();
    $importCounts = $periodImportCounts ?? [];
    $periodPayload = fn (\App\Models\Academic\Period $item): array => [
        'id' => $item->id,
        'name' => $item->name,
        'start_date' => $item->start_date?->toDateString() ?? '',
        'end_date' => $item->end_date?->toDateString() ?? '',
        'uts_start' => $item->uts_start?->toDateString() ?? '',
        'uts_end' => $item->uts_end?->toDateString() ?? '',
        'uas_start' => $item->uas_start?->toDateString() ?? '',
        'uas_end' => $item->uas_end?->toDateString() ?? '',
        'actionUrl' => route('admin.academic.periods.update', $item),
    ];

    $calendarExceptionsJson = $period
        ? $period->calendarExceptions->mapWithKeys(fn ($ex): array => [
            $ex->date->toDateString() => [
                'id' => $ex->id,
                'date' => $ex->date->toDateString(),
                'date_label' => Wita::dayName($ex->date).', '.Wita::date($ex->date),
                'type' => $ex->type->value,
                'type_label' => $ex->type->label(),
                'note' => $ex->note ?? '',
                'update_url' => route('admin.academic.exceptions.update', $ex),
                'delete_url' => route('admin.academic.exceptions.destroy', $ex),
            ],
        ])->all()
        : [];

    $calendarMonths = [];
    if ($period && $period->start_date && $period->end_date) {
        $cursor = $period->start_date->copy()->startOfMonth();
        $endMonth = $period->end_date->copy()->startOfMonth();
        while ($cursor->lessThanOrEqualTo($endMonth)) {
            $calendarMonths[] = [
                'value' => $cursor->format('Y-m'),
                'label' => $cursor->locale('id')->translatedFormat('F Y'),
            ];
            $cursor = $cursor->addMonth();
        }
    }

    $exceptionAddErrors = $errors->any() && (! old('form') || old('form') === 'exception-add');
    $todayStr = now()->toDateString();
    $initialCalendarDate = $exceptionAddErrors ? old('date') : null;
    if (! $initialCalendarDate && $period && $period->start_date && $period->end_date) {
        $initialCalendarDate = ($todayStr >= $period->start_date->toDateString() && $todayStr <= $period->end_date->toDateString())
            ? $todayStr
            : $period->start_date->toDateString();
    }
    $initialYear = $initialCalendarDate ? (int) substr($initialCalendarDate, 0, 4) : (int) now()->year;
    $initialMonth = $initialCalendarDate ? (int) substr($initialCalendarDate, 5, 2) : (int) now()->month;
    $resolvedSelectedDate = $initialCalendarDate ?? $todayStr;
@endphp

<div class="flex flex-col gap-5 admin-page-stack"
     x-data="{
         deleteExceptionUrl: '',
         deleteExceptionLabel: '',
         confirmDeleteException(url, label) {
             this.deleteExceptionUrl = url;
             this.deleteExceptionLabel = label;
             this.$dispatch('open-modal', 'exception-delete');
         },
     }">

    @if ($period)
        @php
            $durationWeeks = ($period->start_date && $period->end_date)
                ? (int) max(1, round($period->start_date->diffInDays($period->end_date) / 7))
                : 0;
        @endphp

        {{-- 1. RINGKASAN SEMESTER AKTIF --}}
        <x-card padding="p-4 sm:p-5" class="flex flex-col gap-4">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-border pb-3">
                <div class="flex flex-wrap items-center gap-2.5">
                    <span class="inline-flex items-center gap-1.5 rounded-full border border-success/30 bg-success-soft px-3 py-1 text-xs font-bold text-success">
                        <span class="size-2 rounded-full bg-success"></span>
                        <span>Semester Aktif</span>
                    </span>
                    <h2 class="text-lg font-bold text-ink">{{ $period->name }}</h2>
                    @if ($durationWeeks > 0)
                        <span class="rounded-full bg-page px-2.5 py-0.5 text-xs font-medium text-muted ring-1 ring-border">
                            ± {{ $durationWeeks }} minggu efektif
                        </span>
                    @endif
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button"
                            class="inline-flex items-center gap-1.5 rounded-control border border-primary/30 bg-primary-soft/60 px-3 py-1.5 text-xs font-semibold text-primary hover:bg-primary hover:text-white transition cursor-pointer"
                            x-on:click="$dispatch('period-open-edit', {{ Js::from($periodPayload($period)) }})">
                        <i data-lucide="calendar-cog" class="size-3.5" aria-hidden="true"></i>
                        <span>Edit Tanggal Semester</span>
                    </button>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-3">
                <div class="rounded-xl border border-border bg-page/70 p-3.5">
                    <div class="flex items-center gap-2 text-xs font-semibold text-muted">
                        <i data-lucide="calendar-days" class="size-3.5 text-primary" aria-hidden="true"></i>
                        <span>Masa Perkuliahan</span>
                    </div>
                    <p class="mt-1.5 text-sm font-bold text-ink">
                        {{ $period->start_date ? Wita::date($period->start_date) : '—' }} – {{ $period->end_date ? Wita::date($period->end_date) : '—' }}
                    </p>
                </div>

                <div class="rounded-xl border border-amber-200/80 bg-amber-50/60 p-3.5">
                    <div class="flex items-center gap-2 text-xs font-semibold text-amber-900">
                        <i data-lucide="file-clock" class="size-3.5 text-amber-700" aria-hidden="true"></i>
                        <span>Periode UTS</span>
                    </div>
                    <p class="mt-1.5 text-sm font-bold text-ink">
                        @if ($period->uts_start && $period->uts_end)
                            {{ Wita::date($period->uts_start) }} – {{ Wita::date($period->uts_end) }}
                        @else
                            <span class="font-medium text-muted">Belum diatur</span>
                        @endif
                    </p>
                </div>

                <div class="rounded-xl border border-indigo-200/80 bg-indigo-50/60 p-3.5">
                    <div class="flex items-center gap-2 text-xs font-semibold text-indigo-900">
                        <i data-lucide="clipboard-check" class="size-3.5 text-indigo-700" aria-hidden="true"></i>
                        <span>Periode UAS</span>
                    </div>
                    <p class="mt-1.5 text-sm font-bold text-ink">
                        @if ($period->uas_start && $period->uas_end)
                            {{ Wita::date($period->uas_start) }} – {{ Wita::date($period->uas_end) }}
                        @else
                            <span class="font-medium text-muted">Belum diatur</span>
                        @endif
                    </p>
                </div>

                <div class="rounded-xl border border-danger/20 bg-danger-soft/40 p-3.5">
                    <div class="flex items-center gap-2 text-xs font-semibold text-danger">
                        <i data-lucide="calendar-off" class="size-3.5" aria-hidden="true"></i>
                        <span>Hari Libur &amp; Pengecualian</span>
                    </div>
                    <p class="mt-1.5 text-sm font-bold text-ink">
                        {{ $period->calendarExceptions->count() }} tanggal tercatat
                    </p>
                </div>
            </div>
        </x-card>

        {{-- 2. KALENDER VISUAL INTERAKTIF & DAFTAR HARI LIBUR --}}
        <div class="grid grid-cols-1 xl:grid-cols-[1.25fr_0.95fr] gap-5"
             x-data="{
                 monthNames: ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'],
                 initialYear: {{ $initialYear }},
                 initialMonth: {{ $initialMonth }},
                 initialSelectedDate: '{{ $resolvedSelectedDate }}',
                 viewYear: {{ $initialYear }},
                 viewMonth: {{ $initialMonth }},
                 selectedDate: '{{ $resolvedSelectedDate }}',
                 formDate: '{{ $exceptionAddErrors ? old('date', $initialCalendarDate ?? '') : ($initialCalendarDate ?? '') }}',
                 todayStr: '{{ $todayStr }}',
                 periodStart: '{{ $period->start_date?->toDateString() ?? '' }}',
                 periodEnd: '{{ $period->end_date?->toDateString() ?? '' }}',
                 utsStart: '{{ $period->uts_start?->toDateString() ?? '' }}',
                 utsEnd: '{{ $period->uts_end?->toDateString() ?? '' }}',
                 uasStart: '{{ $period->uas_start?->toDateString() ?? '' }}',
                 uasEnd: '{{ $period->uas_end?->toDateString() ?? '' }}',
                 semesterMonths: {{ Js::from($calendarMonths) }},
                 exceptions: {{ Js::from($calendarExceptionsJson) }},

                 pad(n) {
                     return String(n).padStart(2, '0');
                 },
                 formatStr(y, m, d) {
                     return y + '-' + this.pad(m) + '-' + this.pad(d);
                 },
                 get currentMonthKey() {
                     return this.viewYear + '-' + this.pad(this.viewMonth);
                 },
                 get calendarMonthOptions() {
                     const current = this.currentMonthKey;
                     if (this.semesterMonths.some((cm) => cm.value === current)) {
                         return this.semesterMonths;
                     }
                     return [
                         { value: current, label: (this.monthNames[this.viewMonth - 1] || '') + ' ' + this.viewYear + ' (di luar semester)' },
                         ...this.semesterMonths,
                     ];
                 },
                 jumpMonth(val) {
                     if (!val || !val.includes('-')) return;
                     const [y, m] = val.split('-').map(Number);
                     if (y && m) {
                         this.viewYear = y;
                         this.viewMonth = m;
                     }
                 },
                 prevMonth() {
                     if (this.viewMonth === 1) {
                         this.viewMonth = 12;
                         this.viewYear--;
                     } else {
                         this.viewMonth--;
                     }
                 },
                 nextMonth() {
                     if (this.viewMonth === 12) {
                         this.viewMonth = 1;
                         this.viewYear++;
                     } else {
                         this.viewMonth++;
                     }
                 },
                 goToday() {
                     const [y, m] = this.todayStr.split('-').map(Number);
                     this.viewYear = y;
                     this.viewMonth = m;
                     this.selectDay(this.todayStr);
                 },
                 selectDay(dateStr) {
                     this.selectedDate = dateStr;
                     this.formDate = dateStr;
                 },
                 get calendarCells() {
                     const firstDay = new Date(this.viewYear, this.viewMonth - 1, 1);
                     const daysInMonth = new Date(this.viewYear, this.viewMonth, 0).getDate();
                     const startDow = (firstDay.getDay() + 6) % 7; // 0 = Senin .. 6 = Minggu
                     const cells = [];

                     for (let i = 0; i < startDow; i++) {
                         cells.push({ empty: true, key: 'empty-start-' + i });
                     }

                     for (let d = 1; d <= daysInMonth; d++) {
                         const dateStr = this.formatStr(this.viewYear, this.viewMonth, d);
                         const dow = (startDow + d - 1) % 7;
                         const isWeekend = dow >= 5;
                         const inPeriod = (!this.periodStart || dateStr >= this.periodStart) && (!this.periodEnd || dateStr <= this.periodEnd);
                         const isUts = !!(this.utsStart && this.utsEnd && dateStr >= this.utsStart && dateStr <= this.utsEnd);
                         const isUas = !!(this.uasStart && this.uasEnd && dateStr >= this.uasStart && dateStr <= this.uasEnd);
                         const exception = this.exceptions[dateStr] || null;
                         const isToday = dateStr === this.todayStr;
                         const isSelected = dateStr === this.selectedDate;

                         cells.push({
                             empty: false,
                             key: dateStr,
                             day: d,
                             dateStr,
                             isWeekend,
                             inPeriod,
                             isUts,
                             isUas,
                             exception,
                             isToday,
                             isSelected,
                         });
                     }

                     const remainder = cells.length % 7;
                     if (remainder > 0) {
                         for (let i = 0; i < 7 - remainder; i++) {
                             cells.push({ empty: true, key: 'empty-end-' + i });
                         }
                     }

                     return cells;
                 },
                 get selectedException() {
                     return this.exceptions[this.selectedDate] || null;
                 },
                 get selectedDateHuman() {
                     if (!this.selectedDate) return '';
                     const [y, m, d] = this.selectedDate.split('-').map(Number);
                     return d + ' ' + (this.monthNames[m - 1] || '') + ' ' + y;
                 },
                 cellClass(cell) {
                     if (cell.exception) {
                         return cell.exception.type === 'holiday'
                             ? 'border-danger/35 bg-danger-soft text-danger hover:bg-danger-soft/90'
                             : 'border-orange-300 bg-orange-50 text-orange-800 hover:bg-orange-100/80';
                     }
                     if (cell.isUts) {
                         return 'border-amber-300/80 bg-amber-50/90 text-amber-900 hover:bg-amber-100/70';
                     }
                     if (cell.isUas) {
                         return 'border-indigo-300/80 bg-indigo-50/90 text-indigo-900 hover:bg-indigo-100/70';
                     }
                     if (!cell.inPeriod) {
                         return 'border-border/50 bg-page/50 text-muted/50 hover:bg-page';
                     }
                     if (cell.isWeekend) {
                         return 'border-border/70 bg-page text-muted hover:bg-border/30';
                     }
                     return 'border-border bg-surface text-ink hover:border-primary/40 hover:bg-primary-soft/30';
                 },
             }"
             :data-editing="(viewYear !== initialYear || viewMonth !== initialMonth || selectedDate !== initialSelectedDate) ? 'true' : null">

            {{-- KIRI: KALENDER VISUAL BULANAN --}}
            <x-card padding="p-4 sm:p-5" class="flex flex-col gap-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h3 class="text-base font-bold text-ink">Kalender Akademik</h3>
                        <p class="text-xs text-muted">Klik tanggal pada kalender untuk langsung mengisi form hari libur.</p>
                    </div>
                    <div class="flex flex-wrap items-center gap-1.5">
                        <button type="button" x-on:click="prevMonth()" aria-label="Bulan sebelumnya" class="inline-flex size-8 items-center justify-center rounded-control border border-border bg-surface text-ink hover:bg-page cursor-pointer transition">
                            <i data-lucide="chevron-left" class="size-4" aria-hidden="true"></i>
                        </button>

                        @if ($calendarMonths !== [])
                            <select :value="currentMonthKey" x-on:change="jumpMonth($event.target.value)" aria-label="Pilih bulan kalender" class="h-8 rounded-control border border-border bg-surface px-2.5 text-xs font-semibold text-ink focus:border-primary focus:outline-none">
                                <template x-for="cm in calendarMonthOptions" :key="cm.value">
                                    <option :value="cm.value" :selected="cm.value === currentMonthKey" x-text="cm.label"></option>
                                </template>
                            </select>
                        @else
                            <span class="px-2 text-sm font-bold text-ink" x-text="monthNames[viewMonth - 1] + ' ' + viewYear"></span>
                        @endif

                        <button type="button" x-on:click="nextMonth()" aria-label="Bulan berikutnya" class="inline-flex size-8 items-center justify-center rounded-control border border-border bg-surface text-ink hover:bg-page cursor-pointer transition">
                            <i data-lucide="chevron-right" class="size-4" aria-hidden="true"></i>
                        </button>
                        <button type="button" x-on:click="goToday()" class="inline-flex h-8 items-center rounded-control border border-border bg-page px-2.5 text-xs font-semibold text-primary hover:bg-primary-soft cursor-pointer transition">
                            Hari Ini
                        </button>
                    </div>
                </div>

                {{-- Nama Bulan Besar + Grid Hari --}}
                <div>
                    <div class="mb-2 flex items-center justify-between">
                        <span class="text-sm font-bold text-primary" x-text="monthNames[viewMonth - 1] + ' ' + viewYear"></span>
                        <span class="text-[11px] text-muted">Zona waktu WITA</span>
                    </div>

                    <div class="grid grid-cols-7 gap-1.5 text-center text-[11px] font-bold uppercase tracking-wide text-muted mb-1.5">
                        <div class="py-1">Sen</div>
                        <div class="py-1">Sel</div>
                        <div class="py-1">Rab</div>
                        <div class="py-1">Kam</div>
                        <div class="py-1">Jum</div>
                        <div class="py-1 text-danger/70">Sab</div>
                        <div class="py-1 text-danger/70">Min</div>
                    </div>

                    <div class="grid grid-cols-7 gap-1.5">
                        <template x-for="cell in calendarCells" :key="cell.key">
                            <div>
                                <div x-show="cell.empty" class="h-[56px] rounded-lg border border-transparent bg-page/30"></div>
                                <button x-show="!cell.empty"
                                        type="button"
                                        x-on:click="selectDay(cell.dateStr)"
                                        :title="cell.exception ? (cell.exception.type_label + (cell.exception.note ? ': ' + cell.exception.note : '')) : (cell.isUts ? 'Periode UTS' : (cell.isUas ? 'Periode UAS' : cell.dateStr))"
                                        :class="[
                                            cellClass(cell),
                                            cell.isToday ? 'ring-2 ring-primary' : '',
                                            cell.isSelected ? 'ring-2 ring-primary/80 ring-offset-1 shadow-sm' : '',
                                        ]"
                                        class="relative flex h-[56px] w-full flex-col items-start justify-between rounded-lg border p-1.5 text-left transition cursor-pointer">
                                    <div class="flex w-full items-center justify-between">
                                        <span class="text-xs font-bold leading-none" x-text="cell.day"></span>
                                        <span x-show="cell.exception"
                                              :class="cell.exception?.type === 'holiday' ? 'bg-danger' : 'bg-orange-500'"
                                              class="size-1.5 rounded-full"></span>
                                    </div>
                                    <div class="w-full truncate text-[10px] font-semibold leading-tight">
                                        <span x-show="cell.exception" x-text="cell.exception?.note || cell.exception?.type_label"></span>
                                        <span x-show="!cell.exception && cell.isUts" class="rounded bg-amber-200/70 px-1 py-0.5 text-[9px] text-amber-950">UTS</span>
                                        <span x-show="!cell.exception && !cell.isUts && cell.isUas" class="rounded bg-indigo-200/70 px-1 py-0.5 text-[9px] text-indigo-950">UAS</span>
                                    </div>
                                </button>
                            </div>
                        </template>
                    </div>
                </div>

                {{-- Info Tanggal Dipilih & Legenda --}}
                <div class="flex flex-col gap-3 border-t border-border pt-3">
                    <div class="flex flex-wrap items-center justify-between gap-2 rounded-control border border-border bg-page/80 px-3 py-2 text-xs">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-semibold text-muted">Dipilih:</span>
                            <span class="font-bold text-ink" x-text="selectedDateHuman"></span>
                            <template x-if="selectedException">
                                <span :class="selectedException.type === 'holiday' ? 'bg-danger-soft text-danger border-danger/30' : 'bg-orange-50 text-orange-800 border-orange-300'"
                                      class="inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] font-semibold">
                                    <span x-text="selectedException.type_label + (selectedException.note ? ' — ' + selectedException.note : '')"></span>
                                </span>
                            </template>
                            <template x-if="!selectedException">
                                <span class="text-muted">Belum ada pengecualian (tanggal terisi di form sebelah kanan)</span>
                            </template>
                        </div>

                        <template x-if="selectedException">
                            <div class="flex items-center gap-1.5">
                                <button type="button"
                                        x-on:click="$dispatch('exception-open-edit', selectedException)"
                                        class="inline-flex items-center gap-1 rounded-control border border-border bg-surface px-2 py-1 text-[11px] font-semibold text-primary hover:bg-primary-soft cursor-pointer">
                                    Edit
                                </button>
                                <button type="button"
                                        x-on:click="confirmDeleteException(selectedException.delete_url, selectedException.date_label)"
                                        class="inline-flex items-center gap-1 rounded-control border border-danger/30 bg-danger-soft/40 px-2 py-1 text-[11px] font-semibold text-danger hover:bg-danger hover:text-white cursor-pointer">
                                    Hapus
                                </button>
                            </div>
                        </template>
                    </div>

                    <div class="flex flex-wrap items-center gap-x-4 gap-y-1.5 text-[11px] text-muted">
                        <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm border border-danger/40 bg-danger-soft"></span> Hari Libur</span>
                        <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm border border-orange-300 bg-orange-50"></span> Tidak Ada Kuliah</span>
                        <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm border border-amber-300 bg-amber-50"></span> Periode UTS</span>
                        <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm border border-indigo-300 bg-indigo-50"></span> Periode UAS</span>
                        <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm ring-2 ring-primary"></span> Hari Ini</span>
                    </div>
                </div>
            </x-card>

            {{-- KANAN: FORM TAMBAH & DAFTAR HARI LIBUR --}}
            <x-card padding="p-4 sm:p-5" class="flex flex-col gap-4">
                <div>
                    <h3 class="text-base font-bold text-ink">Hari Libur &amp; Pengecualian Tanggal</h3>
                    <p class="text-xs text-muted">Tanggal libur otomatis memblokir jadwal agar tidak dihitung kuliah aktif.</p>
                </div>

                <form method="POST" action="{{ route('admin.academic.exceptions.store', $period) }}" class="flex flex-col gap-3 rounded-xl border border-border bg-page/60 p-3.5">
                    @csrf
                    <input type="hidden" name="form" value="exception-add">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <x-field label="Tanggal" name="date" for="exception-add-date" :error-key="$exceptionAddErrors ? 'date' : '__ignore_exception_add_date'" required>
                            <input type="date" id="exception-add-date" name="date" x-model="formDate" required
                                   class="w-full rounded-control border {{ $exceptionAddErrors && $errors->has('date') ? 'border-danger' : 'border-border' }} bg-surface px-3 py-2 text-sm text-ink focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary">
                        </x-field>
                        <x-field label="Sampai (opsional)" name="until" for="exception-add-until" :error-key="$exceptionAddErrors ? 'until' : '__ignore_exception_add_until'">
                            <x-input type="date" id="exception-add-until" name="until" :error-key="$exceptionAddErrors ? 'until' : '__ignore_exception_add_until'" :value="$exceptionAddErrors ? old('until') : null" />
                        </x-field>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <x-field label="Jenis" name="type" for="exception-add-type" :error-key="$exceptionAddErrors ? 'type' : '__ignore_exception_add_type'">
                            <x-select id="exception-add-type" name="type" :error-key="$exceptionAddErrors ? 'type' : '__ignore_exception_add_type'" :options="['holiday' => 'Hari libur', 'no_class' => 'Tidak ada perkuliahan']" :value="$exceptionAddErrors ? old('type', 'holiday') : 'holiday'" />
                        </x-field>
                        <x-field label="Keterangan" name="note" for="exception-add-note" :error-key="$exceptionAddErrors ? 'note' : '__ignore_exception_add_note'">
                            <x-input id="exception-add-note" name="note" :error-key="$exceptionAddErrors ? 'note' : '__ignore_exception_add_note'" :value="$exceptionAddErrors ? old('note') : null" placeholder="Contoh: Dies Natalis" />
                        </x-field>
                    </div>
                    <div class="flex justify-end">
                        <x-button type="submit" size="sm" variant="soft" icon="plus">Tambah ke kalender</x-button>
                    </div>
                </form>

                <div class="flex flex-col gap-2 max-h-[360px] overflow-y-auto custom-scrollbar pr-1">
                    @forelse ($period->calendarExceptions as $exception)
                        @php
                            $exPayload = [
                                'id' => $exception->id,
                                'date' => $exception->date->toDateString(),
                                'date_label' => Wita::dayName($exception->date).', '.Wita::date($exception->date),
                                'type' => $exception->type->value,
                                'note' => $exception->note ?? '',
                                'update_url' => route('admin.academic.exceptions.update', $exception),
                            ];
                            $isHoliday = $exception->type === \App\Enums\CalendarExceptionType::Holiday;
                        @endphp
                        <div class="flex items-center justify-between gap-3 rounded-xl border border-border bg-surface p-2.5 transition hover:border-primary/40 hover:bg-primary-soft/20">
                            <div class="flex items-center gap-3 min-w-0">
                                <div class="flex size-11 shrink-0 flex-col items-center justify-center rounded-lg border {{ $isHoliday ? 'border-danger/30 bg-danger-soft text-danger' : 'border-orange-300 bg-orange-50 text-orange-800' }}">
                                    <span class="text-sm font-extrabold leading-none">{{ $exception->date->format('d') }}</span>
                                    <span class="text-[10px] font-semibold uppercase">{{ $exception->date->locale('id')->translatedFormat('M') }}</span>
                                </div>
                                <div class="min-w-0 flex flex-col gap-0.5">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <span class="text-sm font-semibold text-ink">{{ Wita::dayName($exception->date) }}, {{ Wita::date($exception->date) }}</span>
                                        <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-bold {{ $isHoliday ? 'bg-danger-soft text-danger' : 'bg-orange-100 text-orange-800' }}">
                                            {{ $exception->type->label() }}
                                        </span>
                                    </div>
                                    <span class="truncate text-xs text-muted">{{ $exception->note ?: 'Tanpa keterangan tambahan' }}</span>
                                </div>
                            </div>

                            <div class="flex shrink-0 items-center gap-1.5">
                                <button type="button"
                                        x-on:click="$dispatch('exception-open-edit', {{ Js::from($exPayload) }})"
                                        class="inline-flex items-center gap-1 rounded-control border border-border bg-surface px-2.5 py-1 text-xs font-semibold text-primary hover:bg-primary-soft hover:border-primary/40 transition cursor-pointer"
                                        aria-label="Edit {{ Wita::date($exception->date) }}">
                                    <i data-lucide="pencil" class="size-3.5" aria-hidden="true"></i>
                                    <span>Edit</span>
                                </button>
                                <button type="button"
                                        x-on:click="confirmDeleteException('{{ route('admin.academic.exceptions.destroy', $exception) }}', @js(Wita::date($exception->date)))"
                                        class="inline-flex items-center gap-1 rounded-control border border-danger/30 bg-danger-soft/30 px-2.5 py-1 text-xs font-semibold text-danger hover:bg-danger hover:text-white transition cursor-pointer"
                                        aria-label="Hapus {{ Wita::date($exception->date) }}">
                                    <i data-lucide="trash-2" class="size-3.5" aria-hidden="true"></i>
                                    <span>Hapus</span>
                                </button>
                            </div>
                        </div>
                    @empty
                        <div class="rounded-xl border border-dashed border-border bg-page/50 py-8 text-center">
                            <i data-lucide="calendar-check" class="mx-auto size-7 text-muted/60 mb-2" aria-hidden="true"></i>
                            <p class="text-sm font-medium text-ink">Belum ada hari libur tercatat</p>
                            <p class="text-xs text-muted mt-0.5">Klik tanggal di kalender atau impor dari Excel.</p>
                        </div>
                    @endforelse
                </div>
            </x-card>
        </div>
    @else
        <x-empty-state title="Belum ada semester aktif" message="Klik 'Buka semester baru' atau 'Impor Excel' untuk menyiapkan periode akademik." icon="calendar" />
    @endif

    {{-- 3. TABEL SEMESTER TERSIMPAN (DAPAT DIEDIT, DIAKTIFKAN, DIEKSPOR, & DIHAPUS) --}}
    @if ($periodsList->isNotEmpty())
        <x-card padding="p-4" class="admin-table-card flex flex-col gap-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h3 class="text-base font-bold text-ink">Semester Tersimpan</h3>
                    <p class="text-xs text-muted">Semua semester (aktif maupun non-aktif) dapat diedit tanggalnya, diekspor ke Excel, atau diaktifkan kembali.</p>
                </div>
            </div>

            <x-table-scroll>
                <x-slot:title>Total <strong class="text-ink">{{ $periodsList->count() }}</strong> semester tersimpan</x-slot:title>
                <x-slot:headerActions>
                    <x-table-density-toggle />
                </x-slot:headerActions>
                <table class="sicma-academic-table w-full text-left text-sm">
                    <thead class="sticky top-0 z-20 border-b border-border bg-page text-xs font-semibold text-muted">
                        <tr>
                            <th scope="col" class="px-4 py-3">Semester &amp; Status</th>
                            <th scope="col" class="px-4 py-3">Masa Perkuliahan</th>
                            <th scope="col" class="px-4 py-3">UTS &amp; UAS</th>
                            <th scope="col" class="px-4 py-3 text-center">Ringkasan Data</th>
                            <th scope="col" class="px-4 py-3 text-right">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="bg-surface">
                        @foreach ($periodsList as $listedPeriod)
                            @php
                                $importsCount = $importCounts[$listedPeriod->id] ?? 0;
                                $canDelete = ! $listedPeriod->is_active && $listedPeriod->schedule_versions_count === 0 && $importsCount === 0;
                                $deleteHint = $listedPeriod->is_active
                                    ? 'Semester aktif tidak dapat dihapus. Aktifkan semester lain terlebih dahulu.'
                                    : ($listedPeriod->schedule_versions_count > 0 || $importsCount > 0
                                        ? 'Tidak dapat dihapus karena sudah memiliki jadwal atau riwayat impor.'
                                        : 'Hapus semester tersimpan ini');
                            @endphp
                            <tr class="sicma-table-row {{ $listedPeriod->is_active ? 'sicma-row-selected' : '' }}">
                                <td class="px-4 py-3">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="font-bold text-ink">{{ $listedPeriod->name }}</span>
                                        @if ($listedPeriod->is_active)
                                            <span class="inline-flex items-center gap-1 rounded-full border border-success/30 bg-success-soft px-2 py-0.5 text-[11px] font-bold text-success">
                                                <span class="size-1.5 rounded-full bg-success"></span>
                                                Aktif
                                            </span>
                                        @else
                                            <span class="inline-flex items-center rounded-full border border-border bg-page px-2 py-0.5 text-[11px] font-medium text-muted">
                                                Tersimpan
                                            </span>
                                        @endif
                                    </div>
                                </td>

                                <td class="px-4 py-3 text-xs text-ink">
                                    {{ $listedPeriod->start_date ? Wita::date($listedPeriod->start_date) : '—' }} – {{ $listedPeriod->end_date ? Wita::date($listedPeriod->end_date) : '—' }}
                                </td>

                                <td class="px-4 py-3 text-xs text-muted">
                                    <div class="flex flex-col gap-0.5">
                                        <span>
                                            <strong class="text-ink">UTS:</strong>
                                            @if ($listedPeriod->uts_start && $listedPeriod->uts_end)
                                                {{ Wita::date($listedPeriod->uts_start) }} – {{ Wita::date($listedPeriod->uts_end) }}
                                            @else
                                                Belum diatur
                                            @endif
                                        </span>
                                        <span>
                                            <strong class="text-ink">UAS:</strong>
                                            @if ($listedPeriod->uas_start && $listedPeriod->uas_end)
                                                {{ Wita::date($listedPeriod->uas_start) }} – {{ Wita::date($listedPeriod->uas_end) }}
                                            @else
                                                Belum diatur
                                            @endif
                                        </span>
                                    </div>
                                </td>

                                <td class="px-4 py-3 text-center">
                                    <div class="inline-flex flex-wrap items-center justify-center gap-1.5">
                                        <span class="rounded-full bg-page px-2 py-0.5 text-[11px] font-semibold text-ink ring-1 ring-border">
                                            {{ $listedPeriod->course_offerings_count ?? 0 }} rombel
                                        </span>
                                        <span class="rounded-full bg-page px-2 py-0.5 text-[11px] font-semibold text-muted ring-1 ring-border">
                                            {{ $listedPeriod->calendar_exceptions_count ?? 0 }} libur
                                        </span>
                                    </div>
                                </td>

                                <td class="px-4 py-3 text-right">
                                    <div class="flex flex-wrap items-center justify-end gap-1.5">
                                        @if (! $listedPeriod->is_active)
                                            <form method="POST" action="{{ route('admin.academic.periods.activate', $listedPeriod) }}" class="inline">
                                                @csrf
                                                <button type="submit"
                                                        class="inline-flex items-center gap-1 rounded-control border border-success/40 bg-success-soft/70 px-2.5 py-1 text-xs font-semibold text-success hover:bg-success hover:text-white transition cursor-pointer"
                                                        title="Jadikan {{ $listedPeriod->name }} sebagai semester aktif">
                                                    <i data-lucide="check-circle-2" class="size-3.5" aria-hidden="true"></i>
                                                    <span>Aktifkan</span>
                                                </button>
                                            </form>
                                        @endif

                                        <button type="button"
                                                class="inline-flex items-center gap-1 rounded-control border border-border bg-surface px-2.5 py-1 text-xs font-semibold text-primary hover:bg-primary-soft hover:border-primary/40 transition cursor-pointer"
                                                x-on:click="$dispatch('period-open-edit', {{ Js::from($periodPayload($listedPeriod)) }})">
                                            <i data-lucide="pencil" class="size-3.5" aria-hidden="true"></i>
                                            <span>Edit</span>
                                        </button>

                                        <a href="{{ route('admin.academic.calendar.export', ['period_id' => $listedPeriod->id]) }}"
                                           data-native
                                           download
                                           class="inline-flex items-center gap-1 rounded-control border border-border bg-surface px-2.5 py-1 text-xs font-semibold text-ink hover:bg-page transition"
                                           title="Ekspor kalender {{ $listedPeriod->name }} ke Excel">
                                            <i data-lucide="download" class="size-3.5" aria-hidden="true"></i>
                                            <span>Ekspor</span>
                                        </a>

                                        @if ($canDelete)
                                            <button type="button"
                                                    x-on:click="$dispatch('period-open-delete', {{ Js::from(['id' => $listedPeriod->id, 'name' => $listedPeriod->name, 'actionUrl' => route('admin.academic.periods.destroy', $listedPeriod)]) }})"
                                                    class="inline-flex items-center gap-1 rounded-control border border-danger/30 bg-danger-soft/30 px-2.5 py-1 text-xs font-semibold text-danger hover:bg-danger hover:text-white transition cursor-pointer"
                                                    title="{{ $deleteHint }}">
                                                <i data-lucide="trash-2" class="size-3.5" aria-hidden="true"></i>
                                                <span>Hapus</span>
                                            </button>
                                        @else
                                            <span class="inline-flex items-center gap-1 rounded-control border border-border bg-page px-2.5 py-1 text-xs font-medium text-muted/45 cursor-not-allowed"
                                                  title="{{ $deleteHint }}">
                                                <i data-lucide="trash-2" class="size-3.5" aria-hidden="true"></i>
                                                <span>Hapus</span>
                                            </span>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-table-scroll>
        </x-card>
    @endif

    {{-- MODAL KONFIRMASI HAPUS HARI LIBUR --}}
    <x-modal name="exception-delete" title="Hapus hari libur?" width="max-w-md">
        <p class="mb-5 text-sm text-muted">
            Pengecualian tanggal <strong class="text-ink" x-text="deleteExceptionLabel"></strong> akan dihapus dari kalender akademik.
        </p>
        <form method="POST" :action="deleteExceptionUrl" class="flex flex-wrap items-center justify-end gap-2 border-t border-border pt-3">
            @csrf
            @method('DELETE')
            <x-button type="button" variant="ghost" x-on:click="$dispatch('close-modal', 'exception-delete')">Batal</x-button>
            <x-button type="submit" variant="danger" icon="trash-2">Hapus</x-button>
        </form>
    </x-modal>
</div>
