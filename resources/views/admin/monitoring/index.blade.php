@use('App\Enums\CheckinVerificationStatus')
@use('App\Support\Wita')
@extends('layouts.admin')

@section('title', 'Monitoring Ruang')

@section('breadcrumb-actions')
    <x-button variant="secondary" :href="route('admin.dashboard')">Dashboard</x-button>
@endsection

@section('content')
    @php
        $graceMinutes = (int) config('sicma.checkin.schedule_grace_minutes', 15);
        $baseQuery = array_filter([
            'tanggal' => $date->toDateString(),
            'ruang' => $roomId,
            'jenis' => $type,
        ], fn (mixed $value): bool => $value !== null && $value !== '');

        $kpiCards = [
            [
                'label' => 'Sedang Berlangsung',
                'value' => $summary['active_now'] ?? 0,
                'status' => 'active_now',
                'tone' => 'primary',
                'hint' => 'Slot aktif saat ini',
            ],
            [
                'label' => 'Sudah Terverifikasi',
                'value' => $summary['verified'] ?? 0,
                'status' => 'verified',
                'tone' => 'success',
                'hint' => 'Bukti foto terverifikasi',
            ],
            [
                'label' => "Belum Check-in (>{$graceMinutes} mnt)",
                'value' => $summary['overdue_checkin'] ?? 0,
                'status' => 'overdue_checkin',
                'tone' => 'warning',
                'hint' => 'Melewati masa tenggang',
            ],
            [
                'label' => 'Perlu Tinjau / Ditandai',
                'value' => $summary['needs_review'] ?? (($summary['pending_review'] ?? 0) + ($summary['flagged'] ?? 0)),
                'status' => 'needs_review',
                'tone' => 'danger',
                'hint' => 'Menunggu tinjau & ditandai',
            ],
        ];

        $statusLabels = [
            'active_now' => 'Sedang berlangsung',
            'needs_review' => 'Perlu tinjau (Menunggu + Ditandai)',
            'pending_review' => 'Menunggu tinjauan',
            'verified' => 'Terverifikasi',
            'flagged' => 'Ditandai bermasalah',
            'overdue_checkin' => "Belum check-in (>{$graceMinutes} mnt)",
            'awaiting_checkin' => 'Menunggu check-in',
            'no_keti' => 'Tanpa Keti aktif',
            'upcoming' => 'Akan datang',
            'missed' => 'Terlewat tanpa check-in',
            'released' => 'Ruang dibebaskan',
            'closed' => 'Ruang ditutup',
        ];
    @endphp

    <div class="flex flex-col gap-4 admin-page-stack">
        <x-page-header title="Monitoring ruang">
            <x-slot:subtitle>
                {{ Wita::dayName($date).', '.Wita::longDate($date) }} • <span data-morph-volatile>Diperbarui {{ Wita::clock($nowWita) }}</span>
            </x-slot:subtitle>
            <x-slot:actions>
                <x-button size="sm" variant="secondary" icon="clock" :href="route('admin.usage-logs.index', ['tanggal' => $date->toDateString()])">Log pemakaian</x-button>
            </x-slot:actions>
        </x-page-header>

        {{-- 4 KPI Cards (klik untuk filter cepat status) --}}
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            @foreach ($kpiCards as $kpi)
                @php
                    $isSelected = $statusFilter === $kpi['status'];
                    $targetQuery = $isSelected
                        ? $baseQuery
                        : array_merge($baseQuery, ['status' => $kpi['status']]);
                @endphp
                <a href="{{ route('admin.monitoring.index', $targetQuery) }}"
                   @class([
                       'flex min-w-0 flex-col gap-1 rounded-card border bg-surface px-4 py-3.5 transition hover:border-primary/50 hover:shadow-xs focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary sm:px-5 sm:py-4',
                       'border-primary ring-2 ring-primary/25' => $isSelected,
                       'border-border' => ! $isSelected,
                   ])
                   aria-pressed="{{ $isSelected ? 'true' : 'false' }}">
                    <span class="truncate text-xs font-medium text-muted">{{ $kpi['label'] }}</span>
                    <span @class([
                        'text-2xl font-semibold tabular-nums sm:text-3xl',
                        'text-primary' => $kpi['tone'] === 'primary',
                        'text-success' => $kpi['tone'] === 'success',
                        'text-warning-ink' => $kpi['tone'] === 'warning',
                        'text-danger' => $kpi['tone'] === 'danger',
                    ])>{{ $kpi['value'] }}</span>
                    <span class="truncate text-[11px] text-muted">{{ $kpi['hint'] }}</span>
                </a>
            @endforeach
        </div>

        <x-card padding="p-4" class="admin-table-card flex flex-col gap-3">
            <form method="GET" action="{{ route('admin.monitoring.index') }}" class="flex flex-col gap-2.5">
                <div class="flex flex-wrap items-center gap-2">
                    <input id="monitoring-date-filter"
                           type="date"
                           name="tanggal"
                           value="{{ $date->toDateString() }}"
                           aria-label="Tanggal monitoring"
                           @change="$el.form.requestSubmit()"
                           class="w-full rounded-control border border-border bg-surface px-3 py-2 text-sm text-ink shadow-2xs focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary sm:w-44">

                    <select id="monitoring-room-filter"
                            name="ruang"
                            aria-label="Filter ruang"
                            @change="$el.form.requestSubmit()"
                            class="w-full rounded-control border border-border bg-surface px-3 py-2 text-sm text-ink shadow-2xs focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary sm:w-48">
                        <option value="" @selected($roomId === null)>Semua ruang</option>
                        @foreach ($rooms as $optionValue => $optionLabel)
                            <option value="{{ $optionValue }}" @selected($roomId !== null && (int) $roomId === (int) $optionValue)>{{ $optionLabel }}</option>
                        @endforeach
                    </select>

                    <select id="monitoring-type-filter"
                            name="jenis"
                            aria-label="Filter jenis penggunaan"
                            @change="$el.form.requestSubmit()"
                            class="w-full rounded-control border border-border bg-surface px-3 py-2 text-sm text-ink shadow-2xs focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary sm:w-44">
                        <option value="" @selected($type === null)>Semua jenis</option>
                        <option value="schedule" @selected($type === 'schedule')>Kuliah terjadwal</option>
                        <option value="reservation" @selected($type === 'reservation')>Reservasi Keti</option>
                    </select>

                    <select id="monitoring-status-filter"
                            name="status"
                            aria-label="Filter status check-in"
                            @change="$el.form.requestSubmit()"
                            class="w-full rounded-control border border-border bg-surface px-3 py-2 text-sm text-ink shadow-2xs focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary sm:w-52">
                        <option value="" @selected($statusFilter === null)>Semua status</option>
                        @foreach ($statusLabels as $statusKey => $statusLabel)
                            <option value="{{ $statusKey }}" @selected($statusFilter === $statusKey)>{{ $statusLabel }}</option>
                        @endforeach
                    </select>

                    <div class="flex flex-wrap items-center gap-2">
                        <x-button size="sm" variant="secondary" icon="refresh-cw" :href="route('admin.monitoring.index', request()->query())">Segarkan</x-button>
                        @if ($roomId || $type || $statusFilter || ! $date->isToday())
                            <x-button size="sm" variant="secondary" icon="rotate-ccw" :href="route('admin.monitoring.index')" aria-label="Reset semua filter">Reset</x-button>
                        @endif
                    </div>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex flex-wrap items-center gap-1.5">
                        <a href="{{ route('admin.monitoring.index', array_merge(request()->query(), ['tanggal' => $date->subDay()->toDateString()])) }}"
                           class="inline-flex cursor-pointer items-center gap-1 rounded-full border border-border bg-surface px-3 py-1 text-xs font-medium text-muted transition hover:bg-page hover:text-ink"
                           title="Lihat hari sebelumnya">
                            <i data-lucide="arrow-left" class="size-3.5" aria-hidden="true"></i>
                            <span>Kemarin</span>
                        </a>
                        <a href="{{ route('admin.monitoring.index', array_merge(request()->query(), ['tanggal' => now()->toDateString()])) }}"
                           @class([
                               'inline-flex cursor-pointer items-center rounded-full px-3 py-1 text-xs font-semibold transition',
                               'bg-primary text-white' => $date->isToday(),
                               'border border-border bg-surface text-muted hover:bg-page hover:text-ink' => ! $date->isToday(),
                           ])>
                            Hari Ini
                        </a>
                        <a href="{{ route('admin.monitoring.index', array_merge(request()->query(), ['tanggal' => $date->addDay()->toDateString()])) }}"
                           class="inline-flex cursor-pointer items-center gap-1 rounded-full border border-border bg-surface px-3 py-1 text-xs font-medium text-muted transition hover:bg-page hover:text-ink"
                           title="Lihat hari berikutnya">
                            <span>Besok</span>
                            <i data-lucide="arrow-right" class="size-3.5" aria-hidden="true"></i>
                        </a>
                    </div>

                    <span class="text-xs font-semibold text-ink">
                        {{ Wita::longDate($date) }} • {{ $items->count() }} dari {{ $summary['total'] ?? $items->count() }} slot
                    </span>
                </div>
            </form>

            @if ($items->isEmpty())
                <x-empty-state title="Tidak ada jadwal atau reservasi pada filter ini"
                               message="Coba ubah filter tanggal, ruang, jenis, atau status untuk melihat penggunaan ruang lainnya."
                               icon="camera">
                    @if ($roomId || $type || $statusFilter)
                        <x-button variant="soft" :href="route('admin.monitoring.index', ['tanggal' => $date->toDateString()])">Tampilkan semua slot</x-button>
                    @else
                        <x-button variant="soft" :href="route('admin.monitoring.index', ['tanggal' => $date->subDay()->toDateString()])">Lihat tanggal sebelumnya</x-button>
                    @endif
                </x-empty-state>
            @else
                <x-table-scroll>
                    <x-slot:title>{{ $items->count() }} aktivitas ruang pada {{ Wita::longDate($date) }}</x-slot:title>
                    <x-slot:headerActions>
                        <x-table-density-toggle />
                    </x-slot:headerActions>
                    <table class="w-full text-left text-sm">
                        <thead class="sticky top-0 z-10 border-b border-border bg-page text-xs font-semibold text-muted">
                            <tr>
                                <th scope="col" class="px-4 py-3 font-medium">Ruang</th>
                                <th scope="col" class="px-4 py-3 font-medium whitespace-nowrap">Waktu (WITA)</th>
                                <th scope="col" class="px-4 py-3 font-medium">Jenis &amp; Kegiatan</th>
                                <th scope="col" class="px-4 py-3 font-medium">Penanggung Jawab</th>
                                <th scope="col" class="px-4 py-3 font-medium">Status Check-in</th>
                                <th scope="col" class="px-4 py-3 font-medium">Aksi &amp; Bukti</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            @foreach ($items as $item)
                                @php
                                    $block = $item['block'];
                                    $checkin = $item['checkin'];
                                    $roomName = $item['room']?->name ?? 'Ruang terhapus';
                                    $isReleased = $item['checkin_status'] === 'released' || (bool) ($item['is_released'] ?? false);
                                    $isClosed = $item['checkin_status'] === 'closed';
                                    $isLiveNow = ! $isReleased && ! $isClosed && $nowWita->greaterThanOrEqualTo($item['start_at']) && $nowWita->lessThan($item['end_at']);
                                    $badgeVariant = $checkin !== null
                                        ? $checkin->verification_status->badgeVariant()
                                        : match ($item['checkin_status']) {
                                            'overdue_checkin' => 'warning',
                                            'awaiting_checkin' => 'primary',
                                            'missed', 'closed' => 'danger',
                                            default => 'neutral',
                                        };
                                    $badgeLabel = $checkin !== null
                                        ? $checkin->verification_status->label()
                                        : match ($item['checkin_status']) {
                                            'overdue_checkin' => "Belum check-in (>{$graceMinutes} mnt)",
                                            'awaiting_checkin' => 'Menunggu check-in',
                                            'no_keti' => 'Tanpa Keti aktif',
                                            'upcoming' => 'Akan datang',
                                            'missed' => 'Terlewat tanpa check-in',
                                            'released' => 'Ruang dibebaskan',
                                            'closed' => 'Ruang ditutup',
                                            default => ucfirst(str_replace('_', ' ', (string) $item['checkin_status'])),
                                        };
                                @endphp
                                <tr @class(['bg-page/40' => $isReleased || $isClosed])>
                                    {{-- Ruang --}}
                                    <td class="px-4 py-3 whitespace-nowrap">
                                        <span class="inline-flex items-center rounded-md border border-border bg-page px-2 py-0.5 text-xs font-semibold text-ink">
                                            {{ $roomName }}
                                        </span>
                                    </td>

                                    {{-- Waktu (WITA) --}}
                                    <td class="px-4 py-3 whitespace-nowrap">
                                        <div class="flex flex-col gap-0.5">
                                            <span class="font-medium text-ink">{{ Wita::clock($item['start_at'], false) }}–{{ Wita::clock($item['end_at'], false) }} WITA</span>
                                            @if ($isLiveNow)
                                                <span class="inline-flex w-fit items-center gap-1 rounded bg-primary-soft px-1.5 py-0.5 text-[10px] font-semibold text-primary">
                                                    <span class="size-1.5 rounded-full bg-primary" aria-hidden="true"></span>
                                                    Berlangsung
                                                </span>
                                            @endif
                                        </div>
                                    </td>

                                    {{-- Jenis & Kegiatan / MK + Kelas --}}
                                    <td class="px-4 py-3 min-w-[200px]">
                                        <div class="flex flex-col gap-0.5">
                                            <div class="flex flex-wrap items-center gap-1.5">
                                                <span @class([
                                                    'inline-flex items-center rounded px-1.5 py-0.5 text-[10px] font-bold uppercase tracking-wide',
                                                    'bg-primary-soft text-primary' => $item['source_type'] === 'schedule',
                                                    'bg-page text-muted border border-border' => $item['source_type'] === 'reservation',
                                                ])>
                                                    {{ $item['source_type'] === 'schedule' ? 'Kuliah' : 'Reservasi' }}
                                                </span>
                                                <span class="font-semibold text-ink">{{ $item['title'] }}</span>
                                            </div>
                                            <span class="text-xs text-muted">{{ $item['class_label'] }}</span>
                                        </div>
                                    </td>

                                    {{-- Penanggung Jawab --}}
                                    <td class="px-4 py-3">
                                        <div class="flex flex-col gap-0.5">
                                            <span class="text-sm font-medium text-ink">{{ $item['pic_label'] }}</span>
                                            @if (! $item['has_active_keti'])
                                                <span class="text-[11px] text-muted">Belum ada Keti aktif</span>
                                            @endif
                                        </div>
                                    </td>

                                    {{-- Status Check-in --}}
                                    <td class="px-4 py-3 whitespace-nowrap">
                                        <div class="flex flex-col items-start gap-1">
                                            <x-status-badge :variant="$badgeVariant" :pulse="$item['checkin_status'] === 'overdue_checkin'">
                                                {{ $badgeLabel }}
                                            </x-status-badge>
                                            @if ($checkin)
                                                <span class="text-[11px] text-muted">
                                                    Check-in {{ Wita::time($checkin->checked_in_at) }}
                                                </span>
                                            @elseif ($isReleased && filled($item['release_reason'] ?? null))
                                                <span class="max-w-[16rem] whitespace-normal text-[11px] text-muted">
                                                    {{ $item['release_reason'] }}
                                                </span>
                                            @endif
                                        </div>
                                    </td>

                                    {{-- Aksi / Bukti Foto --}}
                                    <td class="px-4 py-3 whitespace-nowrap">
                                        <div class="flex flex-wrap items-center gap-2">
                                            @if ($checkin)
                                                <button type="button"
                                                        x-data
                                                        x-on:click="$dispatch('open-modal', 'checkin-lightbox-{{ $checkin->id }}')"
                                                        class="inline-flex cursor-pointer items-center gap-2 rounded-control border border-border bg-surface p-1 pr-2.5 text-xs font-semibold text-ink transition hover:border-primary/50 hover:bg-page focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
                                                        aria-label="Lihat bukti foto {{ $roomName }}">
                                                    <img src="{{ route('admin.monitoring.photo', ['checkin' => $checkin, 'v' => $checkin->updated_at?->timestamp]) }}"
                                                         alt="Thumbnail bukti {{ $roomName }}"
                                                         loading="lazy"
                                                         onerror="this.classList.add('hidden'); this.nextElementSibling?.classList.replace('hidden', 'inline-flex');"
                                                         class="size-8 rounded object-cover border border-border bg-page shrink-0">
                                                    <span class="hidden size-8 items-center justify-center rounded border border-border bg-page text-muted shrink-0" title="Foto bukti tidak tersedia">
                                                        <i data-lucide="image-off" class="size-4" aria-hidden="true"></i>
                                                    </span>
                                                    <span>Lihat Foto</span>
                                                </button>
                                            @endif

                                            @if ($item['can_release'])
                                                <x-button size="sm"
                                                          variant="danger-outline"
                                                          icon="lock-open"
                                                          x-data
                                                          x-on:click="$dispatch('open-modal', 'release-block-{{ $block->id }}')">
                                                    Bebaskan Ruang Hari Ini
                                                </x-button>
                                            @endif

                                            @if (! $checkin && ! $item['can_release'])
                                                <span class="text-xs text-muted">—</span>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </x-table-scroll>
            @endif
        </x-card>
    </div>
@endsection

@push('dialogs')
    @foreach ($items as $item)
        @php
            $block = $item['block'];
            $checkin = $item['checkin'];
            $roomName = $item['room']?->name ?? 'Ruang terhapus';
        @endphp

        @if ($checkin)
            @php
                $isThisReviewModal = (string) old('review_checkin_id') === (string) $checkin->id;
                $reviewNoteErrorKey = $isThisReviewModal ? 'review_note' : '__none_review_'.$checkin->id;
                $isAlreadyVerified = $checkin->verification_status === CheckinVerificationStatus::Verified;
            @endphp
            <x-modal :name="'checkin-lightbox-'.$checkin->id"
                     width="max-w-2xl"
                     :title="'Bukti Check-in • '.$roomName"
                     :show="$isThisReviewModal && ($errors->has('review_note') || $errors->has('status'))">
                <div class="flex flex-col gap-4">
                    <div class="flex max-h-[50dvh] w-full items-center justify-center overflow-hidden rounded-control border border-border bg-page">
                        <img src="{{ route('admin.monitoring.photo', ['checkin' => $checkin, 'v' => $checkin->updated_at?->timestamp]) }}"
                             alt="Bukti foto penggunaan {{ $roomName }}"
                             loading="lazy"
                             onerror="this.classList.add('hidden'); this.nextElementSibling?.classList.replace('hidden', 'flex');"
                             class="max-h-[50dvh] w-full object-contain">
                        <div class="hidden w-full flex-col items-center justify-center gap-2 p-6 text-center text-sm text-muted">
                            <i data-lucide="image-off" class="size-8 text-muted/70" aria-hidden="true"></i>
                            <p class="font-semibold text-ink">Foto bukti tidak tersedia atau telah dihapus</p>
                            <p class="text-xs text-muted">Berkas foto tidak ditemukan di penyimpanan (404). Catatan verifikasi tetap tersimpan.</p>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 gap-3 rounded-card border border-border bg-page p-3.5 text-sm sm:grid-cols-2">
                        <div class="flex flex-col gap-0.5">
                            <span class="text-xs text-muted">Kegiatan &amp; Kelas</span>
                            <span class="font-semibold text-ink">{{ $item['title'] }}</span>
                            <span class="text-xs text-muted">{{ $item['class_label'] }}</span>
                        </div>
                        <div class="flex flex-col gap-0.5">
                            <span class="text-xs text-muted">Pengunggah &amp; Waktu Check-in</span>
                            <span class="font-semibold text-ink">{{ $checkin->submitter?->name ?? $item['pic_label'] }}</span>
                            <span class="text-xs text-muted">{{ Wita::stamp($checkin->checked_in_at) }}</span>
                        </div>
                        @if ($checkin->note)
                            <div class="flex flex-col gap-0.5 sm:col-span-2">
                                <span class="text-xs text-muted">Catatan Pengunggah</span>
                                <span class="text-sm text-ink">{{ $checkin->note }}</span>
                            </div>
                        @endif
                        <div class="flex flex-col gap-1 sm:col-span-2">
                            <span class="text-xs text-muted">Status Verifikasi</span>
                            <div class="flex flex-wrap items-center gap-2">
                                <x-status-badge :variant="$checkin->verification_status->badgeVariant()">
                                    {{ $checkin->verification_status->label() }}
                                </x-status-badge>
                                @if ($checkin->review_note)
                                    <span class="text-xs text-muted">• {{ $checkin->review_note }}</span>
                                @endif
                            </div>
                        </div>
                    </div>

                    <div class="flex flex-col gap-3 border-t border-border pt-4">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            @if ($isAlreadyVerified)
                                <span class="inline-flex items-center gap-1.5 rounded-control border border-success/30 bg-success-soft px-3 py-1.5 text-xs font-semibold text-success">
                                    <i data-lucide="circle-check" class="size-4 shrink-0" aria-hidden="true"></i>
                                    <span>Sudah Terverifikasi</span>
                                </span>
                            @else
                                <form method="POST" action="{{ route('admin.monitoring.review', $checkin) }}">
                                    @csrf
                                    <input type="hidden" name="review_checkin_id" value="{{ $checkin->id }}">
                                    <input type="hidden" name="status" value="{{ CheckinVerificationStatus::Verified->value }}">
                                    <x-button type="submit" size="sm" icon="check">
                                        Verifikasi
                                    </x-button>
                                </form>
                            @endif
                        </div>

                        <form method="POST"
                              action="{{ route('admin.monitoring.review', $checkin) }}"
                              class="flex flex-col gap-2.5 rounded-card border border-danger/30 bg-danger-soft/20 p-3.5">
                            @csrf
                            <input type="hidden" name="review_checkin_id" value="{{ $checkin->id }}">
                            <input type="hidden" name="status" value="{{ CheckinVerificationStatus::Flagged->value }}">
                            <x-field label="Tandai Bermasalah (wajib isi catatan)"
                                     name="review_note"
                                     :for="'review-note-'.$checkin->id"
                                     :error-key="$reviewNoteErrorKey"
                                     :required="true">
                                <x-textarea name="review_note"
                                            :id="'review-note-'.$checkin->id"
                                            :error-key="$reviewNoteErrorKey"
                                            rows="2"
                                            maxlength="255"
                                            :value="$checkin->review_note"
                                            placeholder="Contoh: foto buram atau ruang tidak sesuai"
                                            required />
                            </x-field>
                            <div class="flex justify-end">
                                <x-button type="submit" size="sm" variant="danger" icon="flag">
                                    Tandai Bermasalah
                                </x-button>
                            </div>
                        </form>
                    </div>
                </div>
            </x-modal>
        @endif

        @if ($item['can_release'])
            <x-confirm-dialog :name="'release-block-'.$block->id"
                              :title="'Bebaskan '.$roomName.' hari ini?'"
                              :message="$item['title'].' ('.$item['class_label'].') • '.Wita::range($item['start_at'], $item['end_at']).'. Blok jadwal hanya dinonaktifkan untuk hari ini sehingga ruang tersedia untuk kelas lain; jadwal semester tetap utuh.'"
                              :action="route('admin.monitoring.release', $block)"
                              confirm="Bebaskan Ruang Hari Ini"
                              cancel="Batal"
                              icon="lock-open"
                              reason="Alasan pembebasan ruang"
                              :reason-required="true"
                              reason-placeholder="Contoh: kelas konfirmasi kuliah ditiadakan atau pindah daring" />
        @endif
    @endforeach
@endpush
