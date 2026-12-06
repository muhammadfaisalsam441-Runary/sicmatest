@use('App\Support\Wita')
<x-card class="flex flex-col gap-4">
    <h2 class="text-lg font-semibold">Penetapan Draf</h2>
    @if ($errors->any())
        <x-alert variant="danger" title="Penetapan jadwal belum berhasil">
            <ul class="list-disc space-y-0.5 pl-4 text-xs">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </x-alert>
    @endif
    @if ($candidate)
        <p class="text-sm">Draf <strong>v{{ $candidate->version_no }}</strong> • {{ $candidate->source->label() }} • {{ $candidate->period->name }}</p>
        <x-alert :variant="$reviewStatus['ready'] ? 'success' : 'info'" :title="$reviewStatus['label']">
            {{ $reviewStatus['errors'] }} masalah wajib • {{ $reviewStatus['warnings'] }} peringatan.
            {{ $reviewStatus['checked_at'] ? 'Diperiksa '.Wita::stamp($reviewStatus['checked_at']).'.' : 'Jalankan pemeriksaan terlebih dahulu.' }}
        </x-alert>
        <div class="flex flex-wrap items-center gap-3">
            <x-button variant="secondary" icon="list-checks" :href="route('admin.drafts.inspect', $candidate)">Buka Pemeriksaan</x-button>
            <x-button variant="soft" icon="pencil" :href="route('admin.drafts.show', $candidate)">Edit Sesi Draf</x-button>
        </div>
        @if ($reviewStatus['ready'] && auth()->user()->can('publish-schedule'))
            <form method="POST" action="{{ route('admin.drafts.publish', $candidate) }}" x-data="{ confirming: false, submitting: false }"
                  x-on:submit.prevent="if (submitting) { return; } if (confirming) { submitting = true; $el.submit(); } else { confirming = true; }"
                  x-on:sicma:form-error.window="submitting = false"
                  class="flex max-w-xl flex-col gap-4">
                @csrf
                <input type="hidden" name="lock_version" value="{{ $candidate->lock_version }}">
                @error('lock_version')
                    <p class="text-xs font-medium text-danger">{{ $message }}</p>
                @enderror
                <x-field label="Berlaku mulai" name="effective_from">
                    <x-input type="date" name="effective_from" :value="max(now()->toDateString(), $candidate->effective_from?->toDateString() ?? now()->toDateString())"
                             :min="max(now()->toDateString(), $candidate->period?->start_date?->toDateString() ?? now()->toDateString())" :max="$candidate->period?->end_date?->toDateString()" x-bind:readonly="confirming || submitting" required />
                </x-field>
                <x-field label="Catatan revisi (opsional)" name="note"><x-input name="note" maxlength="255" x-bind:readonly="confirming || submitting" placeholder="Catatan penetapan jadwal" /></x-field>
                @if ($reviewStatus['warnings'] > 0)
                    <x-alert title="Peringatan perlu ditinjau">{{ $reviewStatus['warnings'] }} peringatan tersimpan. Tinjau rinciannya pada Pemeriksaan Jadwal sebelum melanjutkan.</x-alert>
                @endif
                <div x-show="confirming" x-cloak class="rounded-control border border-primary/30 bg-primary-soft p-4 text-sm" role="status">
                    Tetapkan draf v{{ $candidate->version_no }} sebagai jadwal resmi sesuai tanggal berlaku di atas? Versi sebelumnya tetap tersimpan dalam riwayat.
                </div>
                <div class="flex flex-wrap gap-3">
                    <x-button variant="secondary" type="button" x-show="confirming" x-bind:disabled="submitting" x-on:click="confirming = false">Kembali</x-button>
                    <x-button type="submit" x-bind:disabled="submitting"><span x-text="submitting ? 'Menetapkan jadwal...' : (confirming ? 'Tetapkan sebagai Jadwal Resmi' : 'Tinjau Penetapan')">Tinjau Penetapan</span></x-button>
                </div>
            </form>
        @elseif ($reviewStatus['ready'])
            <p class="text-sm text-muted">Akun ini tidak memiliki izin menetapkan jadwal.</p>
        @endif
    @else
        @forelse ($candidates as $item)
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-control border border-border p-4">
                <span>Draf v{{ $item->version_no }} • {{ $item->source->label() }}</span>
                <x-button variant="secondary" :href="route('admin.schedules.index', ['tab' => 'penetapan', 'draf' => $item->id])">Tinjau Draf</x-button>
            </div>
        @empty
            <p class="text-sm text-muted">Belum ada draf untuk ditetapkan.</p>
        @endforelse
    @endif
</x-card>
