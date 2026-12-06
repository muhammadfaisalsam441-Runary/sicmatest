@use('App\Enums\CheckinVerificationStatus')
@use('App\Enums\ReservationStatus')
@use('App\Support\Wita')
@use('Illuminate\Support\Str')
@extends('layouts.keti')

@php
    $status = $reservation->status;
    [$title, $subtitle] = match ($status) {
        ReservationStatus::Booked => ['Ruangan berhasil dipesan', 'Pesananmu siap digunakan.'],
        ReservationStatus::InUse => ['Sedang menggunakan ruangan', 'Waktu pemakaianmu mulai tercatat.'],
        ReservationStatus::Finished => ['Penggunaan selesai', 'Terima kasih. Pemakaianmu sudah tercatat.'],
        ReservationStatus::Cancelled => ['Pesanan dibatalkan', 'Informasi ruangan dan pemakaian kelasmu.'],
    };
    $remaining = $status === ReservationStatus::InUse ? max(0, (int) now()->diffInMinutes($reservation->end_at, false)) : null;
    $room = $reservation->room;
    $academicBookingBlocked = ! in_array($reservation->start_at->dayOfWeekIso, config('sicma.scheduler.days'), true)
        && in_array(Str::lower(Str::squish($reservation->purpose)), array_map(fn ($purpose) => Str::lower(Str::squish($purpose)), config('sicma.reservation.academic_purposes')), true);
    if ($academicBookingBlocked && $status === ReservationStatus::Booked) {
        $subtitle = 'Pilih kembali hari kuliah yang sesuai.';
    }
    // Pengganti pertemuan kuliah yang dipindah Keti.
    $reschedule = $reservation->sessionReschedule;
    if ($reschedule && $status === ReservationStatus::Booked) {
        [$title, $subtitle] = ['Pertemuan berhasil dipindahkan', 'Kuliah pengganti siap digunakan.'];
    }
    $isReportError = $errors->has('issue') || old('form_context') === 'report';
    $isCheckinError = $errors->has('photo') || ($errors->has('note') && ! $isReportError);
@endphp

@section('title', $title)

@section('content')
    <div class="flex flex-col gap-6"
         @if ($status->isActive()) x-data="statusPolling({ url: @js(route('keti.reservations.status', $reservation)), interval: {{ (int) config('sicma.polling_seconds') * 1000 }}, version: {{ $reservation->lock_version }}, status: @js($status->value) })" @endif>
        <x-page-header :title="$title" :subtitle="$subtitle" />
        @if ($isCheckinError)
            <x-info-box title="Check-in foto belum berhasil" variant="danger" role="alert">
                <p>{{ $errors->first('photo') ?: $errors->first('note') }}</p>
            </x-info-box>
        @elseif ($isReportError)
            <x-info-box title="Laporan kendala belum terkirim" variant="danger" role="alert">
                <p>{{ $errors->first('issue') ?: $errors->first('note') }}</p>
            </x-info-box>
        @endif
        @if ($reschedule)
            <x-info-box :title="'Kuliah Pengganti: '.$reschedule->session_title">
                <p>Dipindah dari {{ Wita::dayName($reschedule->original_start_at) }}, {{ Wita::longDate($reschedule->original_start_at) }} • {{ Wita::range($reschedule->original_start_at, $reschedule->original_end_at) }} • {{ $reschedule->originalRoom->name }}</p>
                <p>Dosen: {{ $reschedule->lecturers->map(fn ($lecturer) => $lecturer->name.' ('.Str::lower(\App\Enums\TeachingRole::from($lecturer->pivot->role)->label()).')')->implode(', ') }}</p>
            </x-info-box>
        @endif
        @if ($academicBookingBlocked && $status->isActive())
            <x-info-box title="Reservasi perkuliahan di luar hari kuliah">
                <p>Kuliah Pengganti dan Praktikum Tambahan hanya Senin–Jumat. Reservasi ini tidak bisa dimulai atau diperpanjang. Batalkan pesanan yang belum digunakan, lalu pesan ulang pada hari kuliah.</p>
            </x-info-box>
        @endif

        @if ($status === ReservationStatus::Cancelled)
            <x-empty-state title="Pesanan dibatalkan" message="Pembatalan tercatat. Kamu dapat mencari ruangan lain." icon="check">
                <x-button :href="route('keti.search')">Cari ruangan lagi</x-button>
            </x-empty-state>
            <x-card padding="p-4 sm:p-6" class="flex flex-col justify-between gap-2 sm:flex-row sm:items-center">
                <span class="text-sm text-muted">{{ $room->name }} • {{ Wita::date($reservation->start_at) }} {{ Wita::range($reservation->start_at, $reservation->end_at) }} • {{ $reservation->purpose }}</span>
                <span class="text-sm text-muted">Dibatalkan {{ Wita::stamp($reservation->cancelled_at) }}{{ $reservation->cancel_reason ? ' • '.$reservation->cancel_reason : '' }}</span>
            </x-card>
        @else
            <div class="grid grid-cols-1 items-start gap-6 lg:grid-cols-[1fr_390px]">
                <x-card padding="p-4 sm:p-6" class="sicma-card-enter flex flex-col gap-5">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="flex min-w-0 flex-col gap-1">
                            <span class="text-xs font-semibold uppercase tracking-wide text-primary">{{ $reservation->purpose }}</span>
                            <h2 class="text-2xl font-semibold text-ink sm:text-3xl">{{ $room->name }}</h2>
                            <p class="inline-flex items-center gap-1.5 text-sm text-muted">
                                <i data-lucide="map-pin" aria-hidden="true" class="size-4 shrink-0"></i>
                                <span>{{ ($room->building?->name ?? 'Gedung belum didata').', Lantai '.($room->floor ?? '—') }}</span>
                            </p>
                        </div>
                        <x-status-badge :variant="$status->badgeVariant()" :pulse="$status === ReservationStatus::InUse">{{ $status->label() }}</x-status-badge>
                    </div>

                    <div class="flex flex-col gap-3 rounded-control bg-page p-4">
                        <span class="inline-flex items-center gap-1.5 text-xs font-medium text-muted">
                            <i data-lucide="calendar" aria-hidden="true" class="size-3.5"></i>
                            <span>{{ Wita::longDate($reservation->start_at) }}</span>
                        </span>
                        <dl class="grid grid-cols-2 items-end gap-3 sm:gap-4">
                            <div class="flex flex-col gap-0.5">
                                <dt class="text-xs text-muted">Mulai</dt>
                                <dd class="text-lg font-semibold text-ink tabular-nums sm:text-xl">{{ Wita::clock($reservation->actual_start_at ?? $reservation->start_at) }}</dd>
                            </div>
                            <div class="flex flex-col items-end gap-0.5 text-right">
                                <dt class="text-xs text-muted">{{ match ($status) { ReservationStatus::Booked => 'Selesai rencana', ReservationStatus::InUse => 'Batas penggunaan', default => 'Selesai' } }}</dt>
                                <dd class="text-lg font-semibold text-ink tabular-nums sm:text-xl">{{ Wita::clock($reservation->actual_end_at ?? $reservation->end_at) }}</dd>
                            </div>
                        </dl>
                    </div>

                    <div class="flex flex-col gap-1.5 text-sm text-muted">
                        <p class="inline-flex items-center gap-2 font-semibold text-primary">
                            <i data-lucide="user" aria-hidden="true" class="size-4 shrink-0"></i>
                            <span>{{ $reservation->creator->name }} • Kelas {{ $reservation->classGroup->name }}</span>
                        </p>
                        <p class="inline-flex items-center gap-2 text-xs text-muted">
                            <i data-lucide="book-open" aria-hidden="true" class="size-3.5 shrink-0"></i>
                            <span>Kegiatan: {{ $reservation->purpose }}</span>
                        </p>
                    </div>
                    @if (in_array($status, [ReservationStatus::InUse, ReservationStatus::Finished], true) && $reservation->checkin)
                        @php
                            $checkin = $reservation->checkin;
                        @endphp
                        <div class="flex flex-wrap items-center justify-between gap-3 rounded-control border border-border bg-page px-3.5 py-3">
                            <div class="flex min-w-0 flex-col gap-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="inline-flex items-center gap-1.5 text-xs font-semibold text-ink">
                                        <i data-lucide="camera" aria-hidden="true" class="size-3.5 shrink-0 text-primary"></i>
                                        <span>Bukti foto check-in • {{ Wita::clock($checkin->checked_in_at) }}</span>
                                    </span>
                                    <x-status-badge :variant="$checkin->verification_status->badgeVariant()">{{ $checkin->verification_status->label() }}</x-status-badge>
                                </div>
                                @if ($checkin->submitter)
                                    <p class="text-xs text-muted">Diunggah oleh {{ $checkin->submitter->name }}</p>
                                @endif
                                @if ($checkin->review_note)
                                    <p class="text-xs text-danger">Catatan tinjauan: {{ $checkin->review_note }}</p>
                                @endif
                            </div>
                            <div class="flex w-full flex-wrap items-center justify-end gap-2 sm:w-auto">
                                @if ($status === ReservationStatus::InUse && $canManage && $checkin->verification_status === CheckinVerificationStatus::Flagged)
                                    <x-button size="sm" type="button" variant="primary" icon="camera" class="min-h-10 w-full sm:min-h-0 sm:w-auto" x-data="" x-on:click="$dispatch('open-modal', 'kirim-ulang-foto')">Kirim Ulang Foto</x-button>
                                @endif
                                <x-button size="sm" type="button" variant="soft" icon="image" class="min-h-10 w-full sm:min-h-0 sm:w-auto" x-data="" x-on:click="$dispatch('open-modal', 'bukti-checkin-foto')">Lihat Foto</x-button>
                            </div>
                        </div>
                    @endif
                    <hr class="border-border">

                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        @if ($status === ReservationStatus::Booked && $canManage)
                            @unless ($academicBookingBlocked)
                                @if ($canCheckIn ?? false)
                                    <x-button type="button" icon="camera" class="min-h-11 w-full" x-data="" x-on:click="$dispatch('open-modal', 'mulai-gunakan-foto')">Mulai gunakan</x-button>
                                @else
                                    <x-button disabled class="min-h-11 w-full" title="Jendela check-in belum dibuka atau sudah lewat">Mulai gunakan</x-button>
                                @endif
                            @endunless
                            @if (! $reschedule || ! $reschedule->original_start_at->isPast())
                                <x-button variant="danger-outline" class="min-h-11 w-full" x-data x-on:click="$dispatch('open-modal', 'batal-pesanan')">{{ $reschedule ? 'Batalkan pemindahan' : 'Batalkan' }}</x-button>
                            @endif
                            @if ($reschedule && $reschedule->schedule_session_id)
                                <x-button variant="secondary" class="min-h-11 w-full sm:col-span-2" :href="route('keti.meetings.reschedule', ['sesi' => $reschedule->schedule_session_id, 'tanggal' => $reschedule->original_start_at->toDateString(), 'pengganti' => $reservation->id])">Pindahkan lagi</x-button>
                            @endif
                        @elseif ($status === ReservationStatus::InUse && $canManage)
                            <form method="POST" action="{{ route('keti.reservations.finish', $reservation) }}">
                                @csrf
                                <x-button type="submit" class="min-h-11 w-full">Selesai menggunakan</x-button>
                            </form>
                            <x-button variant="secondary" class="min-h-11 w-full" :href="route('keti.rooms.show', $room)">Detail ruangan</x-button>
                        @else
                            <x-button class="min-h-11 w-full" :href="route('keti.search')">Cari ruangan lagi</x-button>
                            <x-button variant="secondary" class="min-h-11 w-full" :href="route('keti.activity')">Lihat aktivitas</x-button>
                        @endif
                    </div>
                </x-card>

                <x-card padding="p-4 sm:p-6" class="sicma-card-enter flex flex-col gap-4" style="--stagger: 1">
                    @if ($status === ReservationStatus::Booked && $academicBookingBlocked)
                        <h2 class="text-xl font-semibold">Pilih hari kuliah</h2>
                        <p class="text-sm text-ink">Pesan ulang untuk Senin–Jumat melalui menu Cari Ruangan.</p>
                        <x-button class="min-h-11 w-full" :href="route('keti.search')">Buka Cari Ruangan</x-button>
                    @elseif ($status === ReservationStatus::Booked)
                        <h2 class="text-xl font-semibold">Sudah berada di ruangan?</h2>
                        <p class="text-sm text-ink">Tekan Mulai gunakan untuk mencatat awal pemakaian. Batalkan jika ruangan tidak jadi dipakai.</p>
                        <p class="rounded-control border border-border bg-page px-3.5 py-2.5 text-xs text-muted tabular-nums">
                            Mulai gunakan dapat ditekan antara <strong class="text-ink">{{ Wita::clock($checkInOpensAt ?? $reservation->start_at->copy()->subMinutes((int) config('sicma.reservation.checkin_open_minutes_before')), false) }}–{{ Wita::clock($checkInClosesAt ?? $reservation->start_at->copy()->addMinutes((int) config('sicma.reservation.checkin_grace_minutes'))) }}</strong>.
                        </p>
                    @elseif ($status === ReservationStatus::InUse)
                        <span class="text-xs font-semibold uppercase tracking-wide text-success">Sedang berlangsung</span>
                        <h2 class="text-xl font-semibold">Sisa waktu penggunaan</h2>
                        <p class="rounded-control bg-success-soft px-4 py-3 text-2xl font-semibold text-success tabular-nums sm:text-3xl">{{ Wita::duration($remaining) }}</p>
                        <p class="text-sm text-ink">Selesaikan penggunaan setelah meninggalkan ruangan.</p>
                        @if ($canManage)
                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                @unless ($academicBookingBlocked)
                                    <x-button variant="secondary" class="min-h-11 w-full" x-data x-on:click="$dispatch('open-modal', 'perpanjang')">+{{ config('sicma.reservation.extend_minutes') }} menit</x-button>
                                @endunless
                                <x-button variant="secondary" class="min-h-11 w-full" x-data x-on:click="$dispatch('open-modal', 'lapor-kendala')">Lapor kendala</x-button>
                            </div>
                        @endif
                    @else
                        <h2 class="text-xl font-semibold">Pemakaian sudah tercatat</h2>
                        <p class="text-sm text-ink">Buka Aktivitas Saya untuk melihat kembali riwayat penggunaanmu.</p>
                    @endif
                    <x-button variant="soft" class="min-h-11 w-full" :href="route('keti.activity', ['cakupan' => 'saya'])">Aktivitas saya</x-button>
                </x-card>
            </div>

            @if ($status === ReservationStatus::Finished)
                <x-card padding="p-4 sm:p-6" class="flex flex-col gap-4">
                    <h2 class="text-lg font-semibold">Riwayat penggunaan terbaru</h2>
                    <x-data-table :headers="['Pengguna', 'Ruangan', 'Kegiatan / kelas', 'Waktu', 'Status']" class="border-0">
                        @foreach ($recent as $item)
                            <tr>
                                <td class="px-3.5 py-3 sm:px-5">Kelas {{ $reservation->classGroup->name }}</td>
                                <td class="px-3.5 py-3 whitespace-nowrap sm:px-5">{{ $item->room->name }}</td>
                                <td class="px-3.5 py-3 sm:px-5">{{ $item->purpose }}</td>
                                <td class="px-3.5 py-3 whitespace-nowrap sm:px-5">{{ Wita::date($item->start_at) }} • {{ Wita::range($item->actual_start_at ?? $item->start_at, $item->actual_end_at ?? $item->end_at) }}</td>
                                <td class="px-3.5 py-3 whitespace-nowrap sm:px-5"><x-status-badge variant="success">Selesai</x-status-badge></td>
                            </tr>
                        @endforeach
                    </x-data-table>
                </x-card>
            @endif
        @endif
    </div>
@endsection

@push('dialogs')
    @if ($status === ReservationStatus::Booked && $canManage && ! $academicBookingBlocked && ($canCheckIn ?? false))
        <x-modal name="mulai-gunakan-foto" title="Check-in Foto Ruangan" width="max-w-md" :show="$isCheckinError">
            <form method="POST" action="{{ route('keti.reservations.start', $reservation) }}" enctype="multipart/form-data" data-native x-data="checkinPhotoInput({ maxKb: {{ (int) config('sicma.checkin.max_photo_kb', 5120) }} })" @submit="onFormSubmit($event)" class="flex flex-col gap-4">
                @csrf
                <p class="text-sm text-muted">Ambil atau unggah foto kondisi ruangan <strong class="text-ink">{{ $room->name }}</strong> untuk memulai penggunaan.</p>

                <div class="flex flex-col gap-2">
                    <label for="reservation-checkin-photo" class="text-sm font-medium text-ink">
                        Foto ruangan @if (config('sicma.checkin.require_photo_for_reservation', true))<span class="text-danger" aria-hidden="true">*</span>@endif
                    </label>
                    <input x-ref="input"
                           id="reservation-checkin-photo"
                           type="file"
                           name="photo"
                           accept="image/jpeg,image/png,image/webp"
                           capture="environment"
                           @if (config('sicma.checkin.require_photo_for_reservation', true)) required @endif
                           @change="onFileChange($event)"
                           :aria-invalid="errorMessage ? 'true' : null"
                           :class="errorMessage ? 'border-danger' : 'border-muted/75'"
                           class="block w-full rounded-control border border-muted/75 bg-surface px-3 py-2.5 text-sm text-ink file:mr-3 file:rounded-control file:border-0 file:bg-primary-soft file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-primary hover:file:bg-primary-soft/80">
                    <p class="text-xs text-muted">Format JPG, PNG, atau WebP • Maksimal {{ number_format((int) config('sicma.checkin.max_photo_kb', 5120) / 1024, 0) }} MB.</p>
                    <p x-show="errorMessage" x-cloak x-text="errorMessage" class="text-xs font-medium text-danger" role="alert"></p>
                    @error('photo')
                        <p class="text-xs font-medium text-danger">{{ $message }}</p>
                    @enderror
                </div>

                <div x-show="previewUrl" x-cloak class="flex flex-col gap-2 rounded-control border border-border bg-page p-3">
                    <img :src="previewUrl" alt="Pratinjau foto check-in" class="max-h-56 w-full rounded-control object-contain">
                    <div class="flex items-center justify-between gap-2 text-xs text-muted">
                        <div class="min-w-0">
                            <p class="truncate font-medium text-ink" x-text="fileName"></p>
                            <p x-text="compressing ? 'Mengompresi foto...' : compressedLabel"></p>
                        </div>
                        <button type="button" x-on:click="clear()" class="inline-flex min-h-9 shrink-0 cursor-pointer items-center gap-1 rounded-control border border-border bg-surface px-2.5 py-1 text-xs font-semibold text-danger hover:bg-danger-soft">
                            <i data-lucide="trash-2" aria-hidden="true" class="size-3.5"></i>
                            <span>Hapus</span>
                        </button>
                    </div>
                </div>

                <x-field label="Catatan (opsional)" name="note" for="reservation-checkin-note" :error-key="$isReportError ? '__none_checkin' : 'note'">
                    <x-input id="reservation-checkin-note" type="text" name="note" :error-key="$isReportError ? '__none_checkin' : 'note'" maxlength="255" placeholder="Contoh: Ruang bersih, proyektor siap dipakai" />
                </x-field>

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <x-button type="button" variant="secondary" class="min-h-11 w-full" x-on:click="$dispatch('close-modal', 'mulai-gunakan-foto')">Batal</x-button>
                    <x-button type="submit" icon="camera" class="min-h-11 w-full" x-bind:disabled="compressing || submitting">Mulai gunakan &amp; Kirim Foto</x-button>
                </div>
            </form>
        </x-modal>
    @endif
    @if ($status === ReservationStatus::InUse && $canManage && $reservation->checkin?->verification_status === CheckinVerificationStatus::Flagged)
        <x-modal name="kirim-ulang-foto" title="Kirim Ulang Foto Check-in" width="max-w-md" :show="$isCheckinError">
            <form method="POST" action="{{ route('keti.reservations.checkin', $reservation) }}" enctype="multipart/form-data" data-native x-data="checkinPhotoInput({ maxKb: {{ (int) config('sicma.checkin.max_photo_kb', 5120) }} })" @submit="onFormSubmit($event)" class="flex flex-col gap-4">
                @csrf
                <p class="text-sm text-muted">Unggah foto baru kondisi ruangan <strong class="text-ink">{{ $room->name }}</strong> untuk menindaklanjuti catatan tinjauan admin.</p>

                <div class="flex flex-col gap-2">
                    <label for="reservation-reupload-photo" class="text-sm font-medium text-ink">
                        Foto ruangan <span class="text-danger" aria-hidden="true">*</span>
                    </label>
                    <input x-ref="input"
                           id="reservation-reupload-photo"
                           type="file"
                           name="photo"
                           accept="image/jpeg,image/png,image/webp"
                           capture="environment"
                           required
                           @change="onFileChange($event)"
                           :aria-invalid="errorMessage ? 'true' : null"
                           :class="errorMessage ? 'border-danger' : 'border-muted/75'"
                           class="block w-full rounded-control border border-muted/75 bg-surface px-3 py-2.5 text-sm text-ink file:mr-3 file:rounded-control file:border-0 file:bg-primary-soft file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-primary hover:file:bg-primary-soft/80">
                    <p class="text-xs text-muted">Format JPG, PNG, atau WebP • Maksimal {{ number_format((int) config('sicma.checkin.max_photo_kb', 5120) / 1024, 0) }} MB.</p>
                    <p x-show="errorMessage" x-cloak x-text="errorMessage" class="text-xs font-medium text-danger" role="alert"></p>
                    @error('photo')
                        <p class="text-xs font-medium text-danger">{{ $message }}</p>
                    @enderror
                </div>

                <div x-show="previewUrl" x-cloak class="flex flex-col gap-2 rounded-control border border-border bg-page p-3">
                    <img :src="previewUrl" alt="Pratinjau foto check-in" class="max-h-56 w-full rounded-control object-contain">
                    <div class="flex items-center justify-between gap-2 text-xs text-muted">
                        <div class="min-w-0">
                            <p class="truncate font-medium text-ink" x-text="fileName"></p>
                            <p x-text="compressing ? 'Mengompresi foto...' : compressedLabel"></p>
                        </div>
                        <button type="button" x-on:click="clear()" class="inline-flex min-h-9 shrink-0 cursor-pointer items-center gap-1 rounded-control border border-border bg-surface px-2.5 py-1 text-xs font-semibold text-danger hover:bg-danger-soft">
                            <i data-lucide="trash-2" aria-hidden="true" class="size-3.5"></i>
                            <span>Hapus</span>
                        </button>
                    </div>
                </div>

                <x-field label="Catatan (opsional)" name="note" for="reservation-reupload-note" :error-key="$isReportError ? '__none_checkin' : 'note'">
                    <x-input id="reservation-reupload-note" type="text" name="note" :error-key="$isReportError ? '__none_checkin' : 'note'" maxlength="255" placeholder="Contoh: Foto ulang ruangan dengan pencahayaan lebih jelas" />
                </x-field>

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <x-button type="button" variant="secondary" class="min-h-11 w-full" x-on:click="$dispatch('close-modal', 'kirim-ulang-foto')">Batal</x-button>
                    <x-button type="submit" icon="camera" class="min-h-11 w-full" x-bind:disabled="compressing || submitting">Kirim Ulang Foto</x-button>
                </div>
            </form>
        </x-modal>
    @endif
    @if (in_array($status, [ReservationStatus::InUse, ReservationStatus::Finished], true) && $reservation->checkin)
        @php
            $checkin = $reservation->checkin;
        @endphp
        <x-modal name="bukti-checkin-foto" title="Bukti Foto Check-in" width="max-w-lg">
            <div class="flex flex-col gap-4">
                <div class="flex max-h-[60dvh] w-full items-center justify-center overflow-hidden rounded-control border border-border bg-page">
                    <img src="{{ route('keti.checkins.photo', ['checkin' => $checkin, 'v' => $checkin->updated_at?->timestamp]) }}"
                         alt="Bukti foto check-in {{ $room->name }}"
                         loading="lazy"
                         onerror="this.classList.add('hidden'); this.nextElementSibling?.classList.replace('hidden', 'flex');"
                         class="max-h-[60dvh] w-full object-contain">
                    <div class="hidden w-full flex-col items-center justify-center gap-2 p-6 text-center text-sm text-muted">
                        <i data-lucide="image-off" class="size-8 text-muted/70" aria-hidden="true"></i>
                        <p class="font-semibold text-ink">Foto bukti tidak tersedia</p>
                        <p class="text-xs text-muted">Berkas foto tidak ditemukan atau sudah melewati masa penyimpanan.</p>
                    </div>
                </div>
                <div class="flex flex-col gap-1.5 rounded-control bg-page p-3.5 text-xs text-muted">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="font-semibold text-ink">{{ $room->name }} • {{ Wita::stamp($checkin->checked_in_at) }}</span>
                        <x-status-badge :variant="$checkin->verification_status->badgeVariant()">{{ $checkin->verification_status->label() }}</x-status-badge>
                    </div>
                    @if ($checkin->submitter)
                        <p>Diunggah oleh: <strong class="text-ink">{{ $checkin->submitter->name }}</strong></p>
                    @endif
                    @if ($checkin->note)
                        <p>Catatan: <span class="text-ink">{{ $checkin->note }}</span></p>
                    @endif
                    @if ($checkin->review_note)
                        <p class="text-danger">Catatan tinjauan: {{ $checkin->review_note }}</p>
                    @endif
                </div>
                <div class="flex justify-end">
                    <x-button type="button" variant="secondary" class="min-h-11 w-full sm:min-h-0 sm:w-auto" x-on:click="$dispatch('close-modal', 'bukti-checkin-foto')">Tutup</x-button>
                </div>
            </div>
        </x-modal>
    @endif
    @if ($status === ReservationStatus::Booked && $reschedule)
        <x-confirm-dialog name="batal-pesanan" title="Batalkan pemindahan {{ $reschedule->session_title }}?"
                          message="Pertemuan kembali ke {{ Wita::date($reschedule->original_start_at) }}, {{ Wita::range($reschedule->original_start_at, $reschedule->original_end_at) }} di {{ $reschedule->originalRoom->name }}."
                          :action="route('keti.reservations.cancel', $reservation)" icon="circle-alert" reason="Alasan (opsional)"
                          confirm="Batalkan pemindahan" cancel="Kembali" />
    @elseif ($status === ReservationStatus::Booked)
        <x-confirm-dialog name="batal-pesanan" title="Batalkan pesanan {{ $room->name }}?"
                          message="{{ Wita::date($reservation->start_at) }}, {{ Wita::range($reservation->start_at, $reservation->end_at) }}. Slot terbuka lagi untuk kelas lain."
                          :action="route('keti.reservations.cancel', $reservation)" icon="circle-alert" reason="Alasan (opsional)"
                          confirm="Batalkan pesanan" cancel="Kembali" />
    @endif
    @if ($status === ReservationStatus::InUse)
        <x-modal name="perpanjang" width="max-w-md">
            <form method="POST" action="{{ route('keti.reservations.extend', $reservation) }}" class="flex flex-col gap-4">
                @csrf
                <h2 class="text-xl font-semibold">Perpanjang pemakaian</h2>
                <p class="text-sm text-muted">Tambahan {{ config('sicma.reservation.extend_minutes') }} menit tersedia selama tidak berbenturan dengan jadwal berikutnya.</p>
                <x-info-box title="{{ $room->name }}"><p>Batas baru: {{ Wita::clock($reservation->end_at->copy()->addMinutes((int) config('sicma.reservation.extend_minutes'))) }}</p></x-info-box>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <x-button variant="secondary" class="min-h-11 w-full" x-on:click="$dispatch('close-modal', 'perpanjang')">Kembali</x-button>
                    <x-button type="submit" class="min-h-11 w-full">Perpanjang {{ config('sicma.reservation.extend_minutes') }} menit</x-button>
                </div>
            </form>
        </x-modal>
        <x-modal name="lapor-kendala" width="max-w-md" :show="$isReportError">
            <form method="POST" action="{{ route('keti.reservations.report', $reservation) }}" class="flex flex-col gap-4">
                @csrf
                <input type="hidden" name="form_context" value="report">
                <h2 class="text-xl font-semibold">Lapor kendala</h2>
                <p class="text-sm text-muted">Pilih kendala fasilitas yang kamu temukan. Laporan akan dicatat untuk pengelola.</p>
                <x-field label="{{ $room->name }}" name="issue">
                    <x-select name="issue" :options="collect(config('sicma.facility_issues'))->mapWithKeys(fn ($issue) => [$issue => $issue])" required />
                </x-field>
                <x-field label="Catatan (opsional)" name="note" for="report-issue-note" :error-key="$isReportError ? 'note' : '__none_report'">
                    <x-textarea id="report-issue-note" name="note" :error-key="$isReportError ? 'note' : '__none_report'" rows="2" maxlength="300" />
                </x-field>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <x-button variant="secondary" class="min-h-11 w-full" x-on:click="$dispatch('close-modal', 'lapor-kendala')">Batal</x-button>
                    <x-button type="submit" class="min-h-11 w-full">Kirim laporan</x-button>
                </div>
            </form>
        </x-modal>
    @endif
@endpush
