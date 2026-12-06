<?php

namespace App\Services\Room;

use App\Enums\CheckinVerificationStatus;
use App\Enums\ReservationStatus;
use App\Enums\RoomBlockSource;
use App\Exceptions\DomainException;
use App\Models\Reservation\Reservation;
use App\Models\Room\RoomBlock;
use App\Models\Room\RoomCheckin;
use App\Models\Scheduling\ScheduleSession;
use App\Models\Scheduling\ScheduleVersion;
use App\Models\User\User;
use App\Services\Account\AuditLogger;
use App\Services\Account\NotificationService;
use App\Support\AvailabilityCache;
use App\Support\Wita;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Pengelolaan bukti foto check-in ruang, tinjauan admin, pembebasan blok jadwal, dan pembersihan file kedaluwarsa.
 */
class RoomCheckinService
{
    public function __construct(
        private AuditLogger $audit,
        private NotificationService $notifications,
        private CheckinPhotoProcessor $photoProcessor,
    ) {}

    /**
     * Simpan atau perbarui bukti foto check-in untuk sebuah reservasi.
     */
    public function recordForReservation(Reservation $reservation, User $actor, UploadedFile $photo, ?string $note = null): RoomCheckin
    {
        $stored = $this->storePhoto($photo);
        $occurrenceDate = CarbonImmutable::instance($reservation->start_at)
            ->setTimezone(config('app.timezone'))
            ->toDateString();

        try {
            /** @var RoomCheckin $checkin */
            $checkin = DB::transaction(function () use ($reservation, $actor, $note, $stored, $occurrenceDate): RoomCheckin {
                $existing = RoomCheckin::query()
                    ->where('reservation_id', $reservation->id)
                    ->lockForUpdate()
                    ->first();

                $oldPhotoPath = $existing?->photo_path;
                $before = $existing?->only(['photo_path', 'note', 'verification_status']);

                $attributes = [
                    'room_block_id' => $reservation->block()->value('id'),
                    'source_type' => 'reservation',
                    'reservation_id' => $reservation->id,
                    'schedule_session_id' => null,
                    'occurrence_date' => $occurrenceDate,
                    'room_id' => $reservation->room_id,
                    'class_group_id' => $reservation->class_group_id,
                    'submitted_by' => $actor->id,
                    'photo_path' => $stored['path'],
                    'photo_mime' => $stored['mime'],
                    'photo_size_bytes' => $stored['size'],
                    'note' => filled($note) ? trim($note) : null,
                    'location_status' => 'not_collected',
                    'verification_status' => CheckinVerificationStatus::Submitted,
                    'reviewed_by' => null,
                    'reviewed_at' => null,
                    'review_note' => null,
                    'checked_in_at' => now(),
                ];

                if ($existing !== null) {
                    $existing->fill($attributes)->save();
                    $checkin = $existing;
                } else {
                    $checkin = RoomCheckin::create($attributes);
                }

                $this->audit->log(
                    'checkin.submitted',
                    $checkin,
                    $before,
                    $checkin->only(['source_type', 'reservation_id', 'room_id', 'class_group_id', 'occurrence_date', 'verification_status']),
                    actor: $actor,
                );

                if ($oldPhotoPath !== null && $oldPhotoPath !== $stored['path']) {
                    DB::afterCommit(static fn (): bool => Storage::disk('local')->delete($oldPhotoPath));
                }

                return $checkin;
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($stored['path']);

            throw $exception;
        }

        return $checkin->fresh(['submitter', 'room', 'classGroup']);
    }

    /**
     * Kirim ulang bukti foto check-in untuk reservasi yang sedang berlangsung setelah ditandai admin.
     *
     * @throws DomainException NOT_CLASS_REPRESENTATIVE | ACCOUNT_NOT_APPROVED | INVALID_STATUS_TRANSITION
     */
    public function reuploadForReservation(Reservation $reservation, User $keti, UploadedFile $photo, ?string $note = null): RoomCheckin
    {
        if (! $keti->isKeti()) {
            throw new DomainException('NOT_CLASS_REPRESENTATIVE', 'Hanya ketua tingkat yang dapat mengirim ulang bukti check-in.');
        }

        if (! $keti->isApprovedKeti()) {
            throw new DomainException('ACCOUNT_NOT_APPROVED', 'Akun Keti belum disetujui atau belum terhubung ke kelas aktif.');
        }

        $reservation->loadMissing('sessionReschedule');
        $classGroup = $keti->activeClassGroup();
        $isParticipant = $classGroup !== null && (
            $reservation->class_group_id === $classGroup->id
            || $reservation->sessionReschedule?->includesClassGroup($classGroup->id) === true
        );

        if (! $isParticipant) {
            throw new DomainException('NOT_CLASS_REPRESENTATIVE', 'Hanya Keti kelas peserta yang dapat mengirim ulang foto check-in reservasi ini.');
        }

        if ($reservation->status !== ReservationStatus::InUse) {
            throw new DomainException('INVALID_STATUS_TRANSITION', 'Kirim ulang foto hanya tersedia selama pemakaian ruangan masih berlangsung.');
        }

        $currentCheckin = RoomCheckin::query()->where('reservation_id', $reservation->id)->first();
        if ($currentCheckin === null || $currentCheckin->verification_status !== CheckinVerificationStatus::Flagged) {
            throw new DomainException('INVALID_STATUS_TRANSITION', 'Kirim ulang foto hanya tersedia untuk bukti check-in yang ditandai admin.');
        }

        $stored = $this->storePhoto($photo);

        try {
            /** @var RoomCheckin $checkin */
            $checkin = DB::transaction(function () use ($reservation, $keti, $note, $stored): RoomCheckin {
                $lockedReservation = Reservation::query()
                    ->whereKey($reservation->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($lockedReservation->status !== ReservationStatus::InUse) {
                    throw new DomainException('INVALID_STATUS_TRANSITION', 'Kirim ulang foto hanya tersedia selama pemakaian ruangan masih berlangsung.');
                }

                $existing = RoomCheckin::query()
                    ->where('reservation_id', $lockedReservation->id)
                    ->lockForUpdate()
                    ->first();

                if ($existing === null || $existing->verification_status !== CheckinVerificationStatus::Flagged) {
                    throw new DomainException('INVALID_STATUS_TRANSITION', 'Kirim ulang foto hanya tersedia untuk bukti check-in yang ditandai admin.');
                }

                $oldPhotoPath = $existing->photo_path;
                $before = $existing->only(['photo_path', 'note', 'verification_status', 'review_note']);

                $existing->fill([
                    'submitted_by' => $keti->id,
                    'photo_path' => $stored['path'],
                    'photo_mime' => $stored['mime'],
                    'photo_size_bytes' => $stored['size'],
                    'note' => filled($note) ? trim($note) : null,
                    'verification_status' => CheckinVerificationStatus::Submitted,
                    'reviewed_by' => null,
                    'reviewed_at' => null,
                    'review_note' => null,
                    'checked_in_at' => now(),
                ])->save();

                $this->audit->log(
                    'checkin.resubmitted',
                    $existing,
                    $before,
                    $existing->only(['source_type', 'reservation_id', 'room_id', 'class_group_id', 'occurrence_date', 'verification_status']),
                    actor: $keti,
                );

                if ($oldPhotoPath !== null && $oldPhotoPath !== $stored['path']) {
                    DB::afterCommit(static fn (): bool => Storage::disk('local')->delete($oldPhotoPath));
                }

                AvailabilityCache::bust();

                return $existing;
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($stored['path']);

            throw $exception;
        }

        return $checkin->fresh(['submitter', 'room', 'classGroup']);
    }

    /**
     * Catat bukti foto check-in untuk pertemuan perkuliahan terjadwal oleh Keti peserta.
     *
     * @throws DomainException NOT_CLASS_REPRESENTATIVE | ACCOUNT_NOT_APPROVED | MEETING_NOT_FOUND | CHECKIN_WINDOW_CLOSED | INVALID_STATUS_TRANSITION
     */
    public function recordForScheduleSession(ScheduleSession $session, CarbonImmutable $date, User $actor, UploadedFile $photo, ?string $note = null): RoomCheckin
    {
        if (! $actor->isKeti()) {
            throw new DomainException('NOT_CLASS_REPRESENTATIVE', 'Hanya ketua tingkat yang dapat melakukan check-in kelas.');
        }

        if (! $actor->isApprovedKeti()) {
            throw new DomainException('ACCOUNT_NOT_APPROVED', 'Akun Keti belum disetujui atau belum terhubung ke kelas aktif.');
        }

        $session->loadMissing('participants');
        $classGroup = $actor->activeClassGroup();

        if ($classGroup === null || ! $session->participants->contains('id', $classGroup->id)) {
            throw new DomainException('NOT_CLASS_REPRESENTATIVE', 'Hanya Keti kelas peserta yang dapat melakukan check-in pertemuan ini.');
        }

        if (! $session->blocksRoom()) {
            throw new DomainException('MEETING_NOT_FOUND', 'Pertemuan ini tidak menempati ruang fisik.');
        }

        $day = CarbonImmutable::instance($date)->setTimezone(config('app.timezone'))->startOfDay();
        $start = $day->addMinutes($session->start_minute);
        $occurrenceDate = $day->toDateString();
        $now = CarbonImmutable::now();
        $opensAt = $start->subMinutes((int) config('sicma.checkin.schedule_open_minutes_before', 15));
        $storedPath = null;

        try {
            /** @var RoomCheckin $checkin */
            $checkin = DB::transaction(function () use ($session, $start, $opensAt, $classGroup, $actor, $photo, $note, $occurrenceDate, $now, &$storedPath): RoomCheckin {
                $block = RoomBlock::query()
                    ->where('source_type', RoomBlockSource::Schedule)
                    ->where('source_id', $session->id)
                    ->where('room_id', $session->room_id)
                    ->where('schedule_version_id', $session->schedule_version_id)
                    ->where('start_at', $start)
                    ->where('is_active', true)
                    ->whereNull('released_at')
                    ->whereIn('schedule_version_id', ScheduleVersion::query()->published()->select('id'))
                    ->lockForUpdate()
                    ->first();

                if ($block === null) {
                    throw new DomainException('MEETING_NOT_FOUND', 'Jadwal ruang aktif untuk pertemuan ini tidak ditemukan.');
                }

                $blockEnd = CarbonImmutable::instance($block->end_at);

                if ($now->lessThan($opensAt) || $now->greaterThanOrEqualTo($blockEnd)) {
                    throw new DomainException(
                        'CHECKIN_WINDOW_CLOSED',
                        'Check-in foto hanya bisa dilakukan pukul '.Wita::clock($opensAt, false).'–'.Wita::clock($blockEnd).'.',
                        [
                            'opens_at' => $opensAt->toIso8601String(),
                            'closes_at' => $blockEnd->toIso8601String(),
                        ],
                    );
                }

                $existing = RoomCheckin::query()
                    ->where('schedule_session_id', $session->id)
                    ->whereDate('occurrence_date', $occurrenceDate)
                    ->where('room_id', $session->room_id)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null && $existing->verification_status === CheckinVerificationStatus::Verified) {
                    throw new DomainException('INVALID_STATUS_TRANSITION', 'Bukti foto check-in sudah diverifikasi admin dan tidak dapat diubah.');
                }

                $stored = $this->storePhoto($photo);
                $storedPath = $stored['path'];

                $oldPhotoPath = $existing?->photo_path;
                $before = $existing?->only(['photo_path', 'note', 'verification_status']);

                $attributes = [
                    'room_block_id' => $block->id,
                    'source_type' => 'schedule',
                    'reservation_id' => null,
                    'schedule_session_id' => $session->id,
                    'occurrence_date' => $occurrenceDate,
                    'room_id' => $session->room_id,
                    'class_group_id' => $classGroup->id,
                    'submitted_by' => $actor->id,
                    'photo_path' => $stored['path'],
                    'photo_mime' => $stored['mime'],
                    'photo_size_bytes' => $stored['size'],
                    'note' => filled($note) ? trim($note) : null,
                    'location_status' => 'not_collected',
                    'verification_status' => CheckinVerificationStatus::Submitted,
                    'reviewed_by' => null,
                    'reviewed_at' => null,
                    'review_note' => null,
                    'checked_in_at' => $now,
                ];

                if ($existing !== null) {
                    $existing->fill($attributes)->save();
                    $checkin = $existing;
                } else {
                    $checkin = RoomCheckin::create($attributes);
                }

                $this->audit->log(
                    'checkin.submitted',
                    $checkin,
                    $before,
                    $checkin->only(['source_type', 'schedule_session_id', 'room_id', 'class_group_id', 'occurrence_date', 'verification_status']),
                    actor: $actor,
                );

                if ($oldPhotoPath !== null && $oldPhotoPath !== $stored['path']) {
                    DB::afterCommit(static fn (): bool => Storage::disk('local')->delete($oldPhotoPath));
                }

                AvailabilityCache::bust();

                return $checkin;
            });
        } catch (Throwable $exception) {
            if ($storedPath !== null) {
                Storage::disk('local')->delete($storedPath);
            }

            throw $exception;
        }

        return $checkin->fresh(['submitter', 'room', 'classGroup']);
    }

    /**
     * Tinjau bukti foto check-in oleh admin (Verifikasi atau Tandai).
     *
     * @throws DomainException INVALID_STATUS_TRANSITION | DATA_INCOMPLETE
     */
    public function review(RoomCheckin $checkin, User $admin, CheckinVerificationStatus $status, ?string $note = null): RoomCheckin
    {
        if ($status === CheckinVerificationStatus::Submitted) {
            throw new DomainException('INVALID_STATUS_TRANSITION', 'Status tinjauan harus Terverifikasi atau Ditandai.');
        }

        if ($status === CheckinVerificationStatus::Flagged && blank($note)) {
            throw new DomainException('DATA_INCOMPLETE', 'Catatan wajib diisi saat menandai bukti check-in.');
        }

        $cleanNote = filled($note) ? trim((string) $note) : null;

        return DB::transaction(function () use ($checkin, $admin, $status, $cleanNote): RoomCheckin {
            $locked = RoomCheckin::query()
                ->whereKey($checkin->id)
                ->with(['submitter', 'room'])
                ->lockForUpdate()
                ->firstOrFail();

            $wasSameFlag = $locked->verification_status === CheckinVerificationStatus::Flagged
                && $locked->review_note === $cleanNote;
            $before = $locked->only(['verification_status', 'reviewed_by', 'reviewed_at', 'review_note']);

            $locked->forceFill([
                'verification_status' => $status,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'review_note' => $cleanNote,
            ])->save();

            $this->audit->log(
                'checkin.reviewed',
                $locked,
                $before,
                $locked->only(['verification_status', 'reviewed_by', 'reviewed_at', 'review_note']),
                $cleanNote,
                $admin,
            );

            AvailabilityCache::bust();

            if ($status === CheckinVerificationStatus::Flagged && $locked->submitter !== null && ! $wasSameFlag) {
                $roomName = $locked->room?->name ?? 'ruangan';
                $notificationData = ['room_checkin_id' => $locked->id];

                if ($locked->reservation_id !== null) {
                    $notificationData['reservation_id'] = $locked->reservation_id;
                }

                if ($locked->schedule_session_id !== null) {
                    $notificationData['schedule_session_id'] = $locked->schedule_session_id;
                    $notificationData['my_class_date'] = $locked->occurrence_date->toDateString();
                }

                $this->notifications->notify(
                    $locked->submitter,
                    'checkin.flagged',
                    'Bukti check-in ditandai admin',
                    "Bukti foto check-in di {$roomName} (".Wita::date($locked->occurrence_date).") ditandai: {$cleanNote}",
                    $notificationData,
                );
            }

            return $locked->fresh(['submitter', 'reviewer', 'room', 'classGroup']);
        });
    }

    /**
     * Lepas blok jadwal ruang hari ini oleh admin agar ruangan bisa dipesan kelas lain.
     *
     * @throws DomainException INVALID_STATUS_TRANSITION | DATA_INCOMPLETE
     */
    public function releaseScheduleBlock(RoomBlock $block, User $admin, string $reason): RoomBlock
    {
        if (blank($reason)) {
            throw new DomainException('DATA_INCOMPLETE', 'Alasan pembebasan ruang wajib diisi.');
        }

        if ($block->source_type !== RoomBlockSource::Schedule || ! $block->is_active || $block->released_at !== null) {
            throw new DomainException('INVALID_STATUS_TRANSITION', 'Hanya blok jadwal aktif yang dapat dibebaskan.');
        }

        $cleanReason = trim($reason);

        return DB::transaction(function () use ($block, $admin, $cleanReason): RoomBlock {
            $locked = RoomBlock::query()
                ->whereKey($block->id)
                ->with('room')
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->source_type !== RoomBlockSource::Schedule || ! $locked->is_active || $locked->released_at !== null) {
                throw new DomainException('INVALID_STATUS_TRANSITION', 'Hanya blok jadwal aktif yang dapat dibebaskan.');
            }

            if ($locked->schedule_version_id !== null
                && ! ScheduleVersion::query()->published()->whereKey($locked->schedule_version_id)->exists()) {
                throw new DomainException('INVALID_STATUS_TRANSITION', 'Hanya blok dari jadwal resmi yang dapat dibebaskan.');
            }

            $now = CarbonImmutable::now(config('app.timezone'));
            $blockStart = CarbonImmutable::instance($locked->start_at)->setTimezone(config('app.timezone'));
            $blockEnd = CarbonImmutable::instance($locked->end_at)->setTimezone(config('app.timezone'));

            if ($blockEnd->lessThanOrEqualTo($now)) {
                throw new DomainException('INVALID_STATUS_TRANSITION', 'Jadwal yang sudah selesai tidak dapat dibebaskan.');
            }

            if (! $blockStart->isSameDay($now)) {
                throw new DomainException('INVALID_STATUS_TRANSITION', 'Hanya blok jadwal hari ini yang dapat dibebaskan.');
            }

            $hasCheckin = RoomCheckin::query()
                ->where('room_block_id', $locked->id)
                ->orWhere(function ($query) use ($locked, $blockStart): void {
                    $query->where('source_type', 'schedule')
                        ->where('schedule_session_id', $locked->source_id)
                        ->where('room_id', $locked->room_id)
                        ->whereDate('occurrence_date', $blockStart->toDateString());
                })
                ->exists();

            if ($hasCheckin) {
                throw new DomainException('INVALID_STATUS_TRANSITION', 'Kelas sudah melakukan check-in foto sehingga ruang tidak dapat dibebaskan.');
            }

            $before = $locked->only(['is_active', 'released_at', 'released_by', 'release_reason']);
            $locked->forceFill([
                'is_active' => false,
                'released_at' => $now,
                'released_by' => $admin->id,
                'release_reason' => $cleanReason,
            ])->save();

            AvailabilityCache::bust();

            $this->audit->log(
                'room_block.released_by_admin',
                $locked,
                $before,
                [
                    'is_active' => false,
                    'released_at' => $now->toIso8601String(),
                    'released_by' => $admin->id,
                    'release_reason' => $cleanReason,
                ],
                $cleanReason,
                $admin,
            );

            $session = ScheduleSession::query()
                ->with('participants')
                ->find($locked->source_id);

            if ($session !== null) {
                $ketis = $this->notifications->ketisOf($session->participants->modelKeys());

                if ($ketis->isNotEmpty()) {
                    $roomName = $locked->room?->name ?? 'ruangan';

                    $this->notifications->notify(
                        $ketis,
                        'room_block.released_by_admin',
                        "Ruang {$roomName} dibebaskan admin",
                        "Jadwal {$session->title} di {$roomName} pada ".Wita::date($locked->start_at).' '.Wita::range($locked->start_at, $locked->end_at)." dilepas oleh admin. Alasan: {$cleanReason}",
                        [
                            'room_block_id' => $locked->id,
                            'schedule_session_id' => $session->id,
                            'my_class_date' => $blockStart->toDateString(),
                        ],
                    );
                }
            }

            return $locked->fresh(['room']);
        });
    }

    /**
     * Hapus file foto check-in di disk local yang melewati masa retensi tanpa menghapus metadata di database.
     */
    public function pruneExpiredPhotos(?int $retentionDays = null): int
    {
        $days = $retentionDays ?? (int) config('sicma.checkin.retention_days', 60);
        $cutoff = CarbonImmutable::now()->subDays($days);
        $disk = Storage::disk('local');
        $deleted = 0;

        RoomCheckin::query()
            ->where('checked_in_at', '<', $cutoff)
            ->whereNotNull('photo_path')
            ->select(['id', 'photo_path'])
            ->chunkById(200, function (Collection $checkins) use ($disk, &$deleted): void {
                foreach ($checkins as $checkin) {
                    if ($disk->exists($checkin->photo_path) && $disk->delete($checkin->photo_path)) {
                        $deleted++;
                    }
                }
            });

        if ($disk->exists('checkins')) {
            foreach ($disk->allFiles('checkins') as $file) {
                if ($disk->lastModified($file) < $cutoff->getTimestamp() && $disk->delete($file)) {
                    $deleted++;
                }
            }
        }

        return $deleted;
    }

    /**
     * Simpan file foto terkompresi (WebP) ke disk local pada folder bulanan.
     *
     * @return array{path: string, mime: string, size: int}
     */
    private function storePhoto(UploadedFile $photo): array
    {
        $directory = 'checkins/'.now()->format('Y/m');

        return $this->photoProcessor->store($photo, $directory, 'local');
    }
}
