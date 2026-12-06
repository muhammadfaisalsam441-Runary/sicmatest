@extends('layouts.admin')

@section('title', 'Pembagian Beban Otomatis')
@section('breadcrumb', 'Pembagian Mengajar|Pembagian Beban Otomatis')

@section('content')
    @php
        $activeMode = $mode ?? ($plan['mode'] ?? 'rebalance');
        $isRebuild = $activeMode === 'rebuild';
        $fillPartnersChecked = (bool) ($fillPartners ?? ($plan['fill_partners'] ?? false));
        $assignCount = count($plan['assigns'] ?? []);
        $trimCount = count($plan['trims'] ?? []);
        $moveCount = count($plan['moves'] ?? []);
        $replacedCount = (int) ($plan['replaced_count'] ?? 0);
        $lockedCount = (int) ($plan['locked_count'] ?? 0);
        $emptyOfferingsCount = (int) ($plan['empty_offerings_count'] ?? 0);
        $stats = $plan['stats'] ?? [];
        $hasActionableChanges = $isRebuild
            ? $assignCount > 0
            : ($assignCount > 0 || $trimCount > 0 || $moveCount > 0);

        $summaryParts = [];
        if ($isRebuild) {
            if ($replacedCount > 0) {
                $summaryParts[] = "{$replacedCount} penugasan tak terkunci akan disusun ulang";
            }
            if ($assignCount > 0) {
                $summaryParts[] = "{$assignCount} penugasan baru diusulkan secara merata";
            }
        } else {
            if ($assignCount > 0) {
                $summaryParts[] = "{$assignCount} penugasan baru diusulkan";
            }
            if ($trimCount > 0) {
                $summaryParts[] = "{$trimCount} anggota tim berlebih diusulkan dirampingkan";
            }
            if ($moveCount > 0) {
                $summaryParts[] = "{$moveCount} penugasan kelas diusulkan pindah dosen";
            }
        }

        $rebalanceUrl = route('admin.teaching.allocation.preview', ['mode' => 'rebalance', 'fill_partners' => 0]);
        $rebuildUrl = route('admin.teaching.allocation.preview', ['mode' => 'rebuild', 'fill_partners' => 1]);
        $refreshUrl = route('admin.teaching.allocation.preview', ['mode' => $activeMode, 'fill_partners' => $fillPartnersChecked ? 1 : 0]);
        $overMaxBefore = collect($plan['loads'])->filter(fn ($load) => $load['max'] !== null && $load['before'] > $load['max'])->count();
        $overMaxAfter = collect($plan['loads'])->filter(fn ($load) => $load['max'] !== null && $load['after'] > $load['max'])->count();
    @endphp
    <div class="flex flex-col gap-5">
        <x-page-header title="Pratinjau Pembagian Beban Dosen" :subtitle="$period->name">
            <x-slot:actions>
                <x-button variant="secondary" :href="route('admin.teaching.index')">Kembali</x-button>
                <x-button variant="secondary" icon="refresh-cw" :href="$refreshUrl" data-native>Hitung Ulang</x-button>
            </x-slot:actions>
        </x-page-header>

        <x-card padding="px-2.5 py-2" class="w-fit max-w-full">
            <x-schedule-steps :current="2" />
        </x-card>

        <x-tabs :items="[
            ['label' => 'Penugasan Dosen & SKS', 'href' => route('admin.teaching.index'), 'active' => false],
            ['label' => 'Bagi Beban Otomatis', 'href' => route('admin.teaching.allocation.preview'), 'active' => true],
            ['label' => 'Atur Fase Pertemuan (UTS/UAS)', 'href' => route('admin.teaching.phases.preview'), 'active' => false],
        ]" />

        {{-- Panel Pemilihan Mode & Opsi Mitra --}}
        <x-card class="flex flex-col gap-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 class="text-sm font-semibold text-ink">Pilih Mode Pembagian Otomatis</h2>
                    <p class="mt-0.5 text-xs text-muted">Semua mode menampilkan pratinjau terlebih dahulu — data di database baru berubah setelah Anda menekan tombol Terapkan.</p>
                </div>
                <span class="inline-flex items-center gap-1.5 rounded-full bg-page px-3 py-1 text-xs font-medium text-muted border border-border">
                    <i data-lucide="lock" class="size-3.5 text-primary" aria-hidden="true"></i>
                    <span>{{ $lockedCount }} penugasan terkunci (selalu dilindungi)</span>
                </span>
            </div>

            <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                <a href="{{ $rebalanceUrl }}"
                   @class([
                       'flex flex-col gap-1.5 rounded-control border p-3.5 transition',
                       'border-primary bg-primary-soft/35 ring-1 ring-primary' => ! $isRebuild,
                       'border-border bg-surface hover:border-primary/50 hover:bg-page' => $isRebuild,
                   ])>
                    <div class="flex items-center justify-between gap-2">
                        <span class="flex items-center gap-2 text-sm font-semibold text-ink">
                            <i data-lucide="sliders-horizontal" class="size-4 text-primary" aria-hidden="true"></i>
                            <span>Perbaiki &amp; Ratakan</span>
                        </span>
                        @if (! $isRebuild)
                            <x-status-badge variant="primary">Aktif</x-status-badge>
                        @endif
                    </div>
                    <p class="text-xs text-muted">Pertahankan susunan dosen saat ini, isi kelas yang masih kosong, rampingkan tim &gt;2 dosen, dan ratakan ketimpangan SKS antar dosen.</p>
                </a>

                <a href="{{ $rebuildUrl }}"
                   @class([
                       'flex flex-col gap-1.5 rounded-control border p-3.5 transition',
                       'border-primary bg-primary-soft/35 ring-1 ring-primary' => $isRebuild,
                       'border-border bg-surface hover:border-primary/50 hover:bg-page' => ! $isRebuild,
                   ])>
                    <div class="flex items-center justify-between gap-2">
                        <span class="flex items-center gap-2 text-sm font-semibold text-ink">
                            <i data-lucide="sparkles" class="size-4 text-primary" aria-hidden="true"></i>
                            <span>Susun Ulang dari Awal (Buat Baru)</span>
                        </span>
                        @if ($isRebuild)
                            <x-status-badge variant="primary">Aktif</x-status-badge>
                        @endif
                    </div>
                    <p class="text-xs text-muted">Reset penugasan yang tidak dikunci, lalu bagi ulang Pengampu &amp; Mitra dari nol secara serentak dan proporsional sesuai target SKS.</p>
                </a>
            </div>

            <form method="GET" action="{{ route('admin.teaching.allocation.preview') }}" class="flex flex-wrap items-center justify-between gap-3 rounded-control border border-border bg-page px-3.5 py-2.5">
                <input type="hidden" name="mode" value="{{ $activeMode }}">
                <input type="hidden" name="fill_partners" value="0">
                <label class="flex items-center gap-2.5 cursor-pointer text-sm text-ink">
                    <input type="checkbox"
                           name="fill_partners"
                           value="1"
                           class="size-4 accent-primary"
                           onchange="this.form.requestSubmit()"
                           @checked($fillPartnersChecked)>
                    <span>
                        @if ($isRebuild)
                            <strong class="font-medium">Bentuk tim 1 Pengampu + 1 Mitra</strong>
                            <span class="block text-xs text-muted">Setiap kelas akan diisi maksimal 2 dosen (Pengampu &amp; Mitra) bila tersedia dosen layak dengan kapasitas SKS.</span>
                        @else
                            <strong class="font-medium">Lengkapi Dosen Mitra untuk kelas yang masih Tunggal</strong>
                            <span class="block text-xs text-muted">Otomatis menambahkan 1 Mitra pada kelas yang baru memiliki Pengampu (maks. 1 Pengampu + 1 Mitra).</span>
                        @endif
                    </span>
                </label>
                <x-button type="submit" variant="secondary" size="sm" icon="refresh-cw">Perbarui Pratinjau</x-button>
            </form>
        </x-card>

        @if ($isRebuild && $replacedCount > 0 && $assignCount > 0)
            <x-alert variant="warning" title="Mode Susun Ulang dari Awal aktif">
                Pratinjau ini akan mengganti <strong>{{ $replacedCount }} penugasan yang tidak dikunci</strong> dengan <strong>{{ $assignCount }} penugasan baru</strong> yang lebih merata.
                @if ($lockedCount > 0)
                    Sebanyak <strong>{{ $lockedCount }} penugasan terkunci (gembok)</strong> tetap dipertahankan apa adanya.
                @else
                    Bila ada kelas yang dosennya tidak ingin berubah, kunci dulu lewat ikon gembok di tab Penugasan Dosen &amp; SKS.
                @endif
            </x-alert>
        @elseif ($isRebuild && $replacedCount > 0 && $assignCount === 0)
            <x-alert variant="danger" title="Susun Ulang dari Awal tidak dapat diterapkan">
                Tidak ada penugasan baru yang dapat diisi untuk menggantikan <strong>{{ $replacedCount }} penugasan tak terkunci</strong>. Lengkapi daftar mata kuliah diampu, status verifikasi, serta target dan maksimum SKS dosen di Data Dosen terlebih dahulu.
            </x-alert>
        @endif

        {{-- Ringkasan Pratinjau & Statistik Cepat --}}
        <x-card>
            <h2 class="font-semibold text-ink">
                @if ($summaryParts !== [])
                    {{ implode(' · ', $summaryParts) }}
                @else
                    0 penugasan kelas diusulkan pindah dosen
                @endif
            </h2>

            <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-3">
                <div class="rounded-control border border-border bg-page px-3.5 py-2.5">
                    <div class="text-xs text-muted">Komposisi Kelas (Saat ini → Setelah)</div>
                    <div class="mt-1 text-sm font-semibold text-ink">
                        Tim {{ $stats['before_team'] ?? 0 }} → <span class="text-primary">{{ $stats['after_team'] ?? 0 }}</span>
                        <span class="mx-1 text-muted">·</span>
                        Tunggal {{ $stats['before_single'] ?? 0 }} → {{ $stats['after_single'] ?? 0 }}
                        @if (($stats['before_empty'] ?? 0) > 0 || ($stats['after_empty'] ?? 0) > 0)
                            <span class="mx-1 text-muted">·</span>
                            Kosong {{ $stats['before_empty'] ?? 0 }} → {{ $stats['after_empty'] ?? 0 }}
                        @endif
                    </div>
                </div>
                <div class="rounded-control border border-border bg-page px-3.5 py-2.5">
                    <div class="text-xs text-muted">Rentang SKS Dosen (Min – Maks)</div>
                    <div class="mt-1 text-sm font-semibold text-ink">
                        @if (($stats['before_min_sks'] ?? null) !== null)
                            {{ $stats['before_min_sks'] }}–{{ $stats['before_max_sks'] }}
                        @else
                            0
                        @endif
                        →
                        <span class="text-primary">
                            @if (($stats['after_min_sks'] ?? null) !== null)
                                {{ $stats['after_min_sks'] }}–{{ $stats['after_max_sks'] }} SKS
                            @else
                                0 SKS
                            @endif
                        </span>
                    </div>
                </div>
                <div class="rounded-control border border-border bg-page px-3.5 py-2.5">
                    <div class="text-xs text-muted">Dosen Melebihi Maksimum SKS</div>
                    <div class="mt-1 text-sm font-semibold text-ink">
                        {{ $overMaxBefore }} saat ini → <span @class(['text-danger' => $overMaxAfter > 0, 'text-success' => $overMaxAfter === 0])>{{ $overMaxAfter }} setelah diterapkan</span>
                    </div>
                </div>
            </div>

            <p class="mt-3 text-sm font-medium text-ink">Dosen melebihi maksimum {{ $overMaxBefore }} saat ini, menjadi {{ $overMaxAfter }} setelah usulan diterapkan.</p>

            @if ($plan['affected_sessions'] > 0)
                <p class="mt-2 text-sm text-muted">Penerapan akan membuat draf jadwal baru dari v{{ $plan['base_version_no'] }} untuk memperbarui tim pada {{ $plan['affected_sessions'] }} sesi terkait. Tinjau bentrok jadwal pada draf tersebut sebelum menetapkannya.</p>
            @endif
            @error('fingerprint')
                <p class="mt-3 font-medium text-danger" role="alert">{{ $message }}</p>
            @enderror
            @if ($hasActionableChanges)
                <form method="POST"
                      action="{{ route('admin.teaching.allocation.apply') }}"
                      class="mt-4"
                      @if ($isRebuild && $replacedCount > 0) x-data="{ confirmingRebuild: false }" @endif>
                    @csrf
                    <input type="hidden" name="fingerprint" value="{{ $plan['fingerprint'] }}">
                    <input type="hidden" name="mode" value="{{ $activeMode }}">
                    <input type="hidden" name="fill_partners" value="{{ $fillPartnersChecked ? 1 : 0 }}">
                    @if ($isRebuild && $replacedCount > 0)
                        <div x-show="!confirmingRebuild">
                            <x-button type="button" icon="check" x-on:click="confirmingRebuild = true">
                                Terapkan Susunan Baru
                            </x-button>
                        </div>
                        <div x-show="confirmingRebuild" x-cloak class="flex flex-col gap-3 rounded-control border border-warning/40 bg-warning-soft/50 p-3.5">
                            <p class="text-sm text-ink">
                                Yakin ingin mengganti <strong>{{ $replacedCount }} penugasan tak terkunci</strong> dengan <strong>{{ $assignCount }} penugasan baru</strong>?
                                @if ($lockedCount > 0)
                                    Sebanyak {{ $lockedCount }} penugasan terkunci tetap dipertahankan.
                                @endif
                            </p>
                            <div class="flex flex-wrap items-center gap-2">
                                <x-button type="button" variant="secondary" size="sm" x-on:click="confirmingRebuild = false">Batal</x-button>
                                <x-button type="submit" size="sm" icon="check">Ya, Terapkan Susunan Baru</x-button>
                            </div>
                        </div>
                    @else
                        <x-button type="submit" icon="check">
                            {{ $isRebuild ? 'Terapkan Susunan Baru' : 'Terapkan Pembagian Beban' }}
                        </x-button>
                    @endif
                </form>
            @elseif ($isRebuild && $replacedCount > 0 && $assignCount === 0)
                <p class="mt-3 text-sm text-danger">Penghapusan massal diblokir otomatis karena 0 penugasan baru dapat diisi. Periksa keahlian, status verifikasi, serta target &amp; maksimum SKS dosen di Data Dosen.</p>
            @elseif ($emptyOfferingsCount > 0)
                <p class="mt-3 text-sm text-ink">Terdapat {{ $emptyOfferingsCount }} penawaran kelas yang belum memiliki dosen pengampu, namun belum dapat diisi otomatis. Pastikan daftar mata kuliah diampu, status terverifikasi, serta target &amp; maksimum SKS dosen sudah terisi di Data Dosen.</p>
            @else
                <p class="mt-3 text-sm text-ink">Belum ditemukan pemindahan maupun perampingan yang memperbaiki pembagian dengan kelayakan, batas SKS, dan kunci saat ini. Periksa daftar mata kuliah serta target dosen di Data Dosen.</p>
            @endif
        </x-card>

        @if ($plan['warnings'] !== [])
            <x-card>
                <h2 class="font-semibold text-ink">Masih perlu ditinjau</h2>
                <ul class="mt-3 list-disc space-y-2 pl-5 text-sm text-muted">
                    @foreach ($plan['warnings'] as $warning)
                        <li>{{ $warning }}</li>
                    @endforeach
                </ul>
                <x-button variant="ghost" :href="route('admin.lecturers.index')">Buka Data Dosen</x-button>
            </x-card>
        @endif

        @if ($assignCount > 0)
            <x-card>
                <h2 class="mb-3 font-semibold text-ink">
                    {{ $isRebuild ? 'Pratinjau susunan penugasan baru' : 'Usulan penugasan baru (pengampu / mitra)' }}
                </h2>
                <x-table-scroll>
                    <table class="w-full text-left text-sm">
                        <thead class="sticky top-0 z-10 border-b border-border bg-page text-xs font-semibold text-muted">
                            <tr><th scope="col" class="px-3 py-2">Mata kuliah dan kelas</th><th scope="col" class="px-3 py-2">Peran</th><th scope="col" class="px-3 py-2">SKS</th><th scope="col" class="px-3 py-2">Dosen diusulkan</th></tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            @foreach ($plan['assigns'] as $assign)
                                <tr>
                                    <td class="px-3 py-3">{{ $assign['label'] }}</td>
                                    <td class="px-3 py-3">
                                        <x-status-badge :variant="$assign['role_value'] === 'lead' ? 'primary' : 'neutral'">{{ $assign['role'] }}</x-status-badge>
                                    </td>
                                    <td class="px-3 py-3">{{ $assign['sks'] }}</td>
                                    <td class="px-3 py-3 font-semibold text-primary">{{ $assign['lecturer_name'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </x-table-scroll>
            </x-card>
        @endif

        @if ($trimCount > 0)
            <x-card>
                <h2 class="mb-3 font-semibold text-ink">Usulan perampingan tim (maks. 1 Pengampu + 1 Mitra)</h2>
                <x-table-scroll>
                    <table class="w-full text-left text-sm">
                        <thead class="sticky top-0 z-10 border-b border-border bg-page text-xs font-semibold text-muted">
                            <tr><th scope="col" class="px-3 py-2">Mata kuliah dan kelas</th><th scope="col" class="px-3 py-2">Peran</th><th scope="col" class="px-3 py-2">SKS</th><th scope="col" class="px-3 py-2">Dosen dilepas</th><th scope="col" class="px-3 py-2">Alasan pemilihan</th></tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            @foreach ($plan['trims'] as $trim)
                                <tr>
                                    <td class="px-3 py-3">{{ $trim['label'] }}</td>
                                    <td class="px-3 py-3">
                                        <x-status-badge :variant="($trim['role'] ?? '') === 'Pengampu' ? 'primary' : 'neutral'">{{ $trim['role'] ?? 'Mitra' }}</x-status-badge>
                                    </td>
                                    <td class="px-3 py-3">{{ $trim['sks'] }}</td>
                                    <td class="px-3 py-3 font-semibold text-danger">{{ $trim['lecturer_name'] }}</td>
                                    <td class="px-3 py-3 text-muted">{{ $trim['reason'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </x-table-scroll>
            </x-card>
        @endif

        @if ($plan['moves'] !== [])
            <x-card>
                <h2 class="mb-3 font-semibold text-ink">Usulan perpindahan penugasan</h2>
                <x-table-scroll>
                    <table class="w-full text-left text-sm">
                        <thead class="sticky top-0 z-10 border-b border-border bg-page text-xs font-semibold text-muted">
                            <tr><th scope="col" class="px-3 py-2">Mata kuliah dan kelas</th><th scope="col" class="px-3 py-2">Peran</th><th scope="col" class="px-3 py-2">SKS</th><th scope="col" class="px-3 py-2">Dosen saat ini</th><th scope="col" class="px-3 py-2">Dosen penerima</th></tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            @foreach ($plan['moves'] as $move)
                                <tr>
                                    <td class="px-3 py-3">{{ $move['label'] }}</td><td class="px-3 py-3">{{ $move['role'] }}</td>
                                    <td class="px-3 py-3">{{ $move['sks'] }}</td><td class="px-3 py-3">{{ $move['from_name'] }}</td><td class="px-3 py-3 font-semibold text-primary">{{ $move['to_name'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </x-table-scroll>
            </x-card>
        @endif

        <x-card>
            <h2 class="mb-3 font-semibold text-ink">Perbandingan SKS Semester</h2>
            <x-table-scroll>
                <table class="w-full text-left text-sm">
                    <thead class="sticky top-0 z-10 border-b border-border bg-page text-xs font-semibold text-muted">
                        <tr><th scope="col" class="px-3 py-2">Dosen</th><th scope="col" class="px-3 py-2">Saat ini</th><th scope="col" class="px-3 py-2">Setelah diterapkan</th><th scope="col" class="px-3 py-2">Target</th><th scope="col" class="px-3 py-2">Maksimum</th><th scope="col" class="px-3 py-2">Status</th></tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @forelse (collect($plan['loads'])->sortBy('name') as $load)
                            @php
                                $overMaxAfter = $load['max'] !== null && $load['after'] > $load['max'];
                                $changed = (float) $load['before'] !== (float) $load['after'];
                            @endphp
                            <tr @class([
                                'bg-danger-soft/40' => $overMaxAfter,
                                'bg-primary-soft/25' => ! $overMaxAfter && $changed,
                            ])>
                                <td class="px-3 py-3 font-medium text-ink">{{ $load['name'] }}</td>
                                <td class="px-3 py-3">{{ $load['before'] }}</td>
                                <td @class(['px-3 py-3 font-semibold', 'text-danger' => $overMaxAfter, 'text-primary' => ! $overMaxAfter && $changed])>{{ $load['after'] }}</td>
                                <td class="px-3 py-3">{{ $load['target'] ?? 'Belum diisi' }}</td>
                                <td class="px-3 py-3">{{ $load['max'] ?? 'Belum diisi' }}</td>
                                <td class="px-3 py-3">
                                    @if ($overMaxAfter)
                                        <x-status-badge variant="danger">Melebihi maks.</x-status-badge>
                                    @elseif ($changed)
                                        <x-status-badge variant="primary">Berubah</x-status-badge>
                                    @else
                                        <x-status-badge variant="neutral">Tetap</x-status-badge>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-3 py-6 text-center text-sm text-muted">Belum ada beban SKS dosen yang tercatat pada semester aktif ini.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </x-table-scroll>
        </x-card>
    </div>
@endsection
