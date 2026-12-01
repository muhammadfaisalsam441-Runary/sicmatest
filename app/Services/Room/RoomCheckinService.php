<?php

namespace App\Services\Room;

use App\Enums\CheckinVerificationStatus;
use App\Enums\RoomBlockSource;
use App\Exceptions\DomainException;
use App\Models\Reservation\Reservation;
use App\Models\Room\RoomBlock;
use App\Models\Room\RoomCheckin;
use App\Models\Scheduling\ScheduleSession;
use App\Models\User\User;
use App\Services\Account\AuditLogger;
use App\Services\Account\NotificationService;
use App\Support\AvailabilityCache;
use App\Support\Wita;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Pengelolaan bukti foto check-in ruang, tinjauan admin, pembebasan blok jadwal, dan pembersihan file kedaluwarsa.
 */
class RoomCheckinService
{
    public function __construct(
        private AuditLogger $audit,
        private NotificationService $notifications,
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
            /** @var array{checkin: RoomCheckin, oldPhotoPath: ?string} $result */
            $result = DB::transaction(function () use ($reservation, $actor, $note, $stored, $occurrenceDate): array {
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
                );

                return [
                    'checkin' => $checkin,
                    'oldPhotoPath' => $oldPhotoPath,
                ];
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($stored['path']);

            throw $exception;
        }

        if ($result['oldPhotoPath'] !== null && $result['oldPhotoPath'] !== $stored['path']) {
            Storage::disk('local')->delete($result['oldPhotoPath']);
        }

        return $result['checkin']->fresh(['submitter', 'room', 'classGroup']);
    }

    /**
     * Catat bukti foto check-in untuk pertemuan perkuliahan terjadwal oleh Keti peserta.
     *
     * @throws DomainException NOT_CLASS_REPRESENTATIVE | ACCOUNT_NOT_APPROVED | MEETING_NOT_FOUND | CHECKIN_WINDOW_CLOSED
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

        $block = RoomBlock::query()
            ->where('source_type', RoomBlockSource::Schedule)
            ->where('source_id', $session->id)
            ->where('start_at', $start)
            ->where('is_active', true)
            ->first();

        if ($block === null) {
            throw new DomainException('MEETING_NOT_FOUND', 'Jadwal ruang aktif untuk pertemuan ini tidak ditemukan.');
        }

        $now = CarbonImmutable::now();
        $opensAt = $start->subMinutes((int) config('sicma.checkin.schedule_open_minutes_before', 15));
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

        $stored = $this->storePhoto($photo);
        $occurrenceDate = $day->toDateString();

        try {
            /** @var array{checkin: RoomCheckin, oldPhotoPath: ?string} $result */
            $result = DB::transaction(function () use ($session, $block, $classGroup, $actor, $note, $stored, $occurrenceDate, $now): array {
                $existing = RoomCheckin::query()
                    ->where('schedule_session_id', $session->id)
                    ->whereDate('occurrence_date', $occurrenceDate)
                    ->where('room_id', $session->room_id)
                    ->lockForUpdate()
                    ->first();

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
                );

                return [
                    'checkin' => $checkin,
                    'oldPhotoPath' => $oldPhotoPath,
                ];
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($stored['path']);

            throw $exception;
        }

        if ($result['oldPhotoPath'] !== null && $result['oldPhotoPath'] !== $stored['path']) {
            Storage::disk('local')->delete($result['oldPhotoPath']);
        }

        return $result['checkin']->fresh(['submitter', 'room', 'classGroup']);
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
            );

            if ($status === CheckinVerificationStatus::Flagged && $locked->submitter !== null) {
                $roomName = $locked->room?->name ?? 'ruangan';

                $this->notifications->notify(
                    $locked->submitter,
                    'checkin.flagged',
                    'Bukti check-in ditandai admin',
                    "Bukti foto check-in di {$roomName} (".Wita::date($locked->occurrence_date).") ditandai: {$cleanNote}",
                    ['room_checkin_id' => $locked->id],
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

        if ($block->source_type !== RoomBlockSource::Schedule || ! $block->is_active) {
            throw new DomainException('INVALID_STATUS_TRANSITION', 'Hanya blok jadwal aktif yang dapat dibebaskan.');
        }

        $cleanReason = trim($reason);

        return DB::transaction(function () use ($block, $admin, $cleanReason): RoomBlock {
            $locked = RoomBlock::query()
                ->whereKey($block->id)
                ->with('room')
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->source_type !== RoomBlockSource::Schedule || ! $locked->is_active) {
                throw new DomainException('INVALID_STATUS_TRANSITION', 'Hanya blok jadwal aktif yang dapat dibebaskan.');
            }

            $before = $locked->only(['is_active']);
            $locked->forceFill(['is_active' => false])->save();

            AvailabilityCache::bust();

            $this->audit->log(
                'room_block.released_by_admin',
                $locked,
                $before,
                ['is_active' => false, 'released_by' => $admin->id],
                $cleanReason,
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

        $expiredPaths = RoomCheckin::query()
            ->where('checked_in_at', '<', $cutoff)
            ->whereNotNull('photo_path')
            ->pluck('photo_path');

        foreach ($expiredPaths as $path) {
            if ($disk->exists($path) && $disk->delete($path)) {
                $deleted++;
            }
        }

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
     * Simpan file foto ke disk local pada folder bulanan dengan nama UUID.
     *
     * @return array{path: string, mime: string, size: int}
     */
    private function storePhoto(UploadedFile $photo): array
    {
        $extension = strtolower(trim((string) ($photo->extension() ?: $photo->getClientOriginalExtension())));

        if ($extension === '') {
            $extension = 'jpg';
        }

        $directory = 'checkins/'.now()->format('Y/m');
        $filename = Str::uuid().'.'.$extension;
        $path = $photo->storeAs($directory, $filename, 'local');

        if ($path === false) {
            throw new RuntimeException('Gagal menyimpan foto check-in ke penyimpanan lokal.');
        }

        $mime = Str::limit((string) ($photo->getMimeType() ?: ($photo->getClientMimeType() ?: 'image/jpeg')), 50, '');
        $size = max(0, (int) ($photo->getSize() ?: 0));

        return [
            'path' => $path,
            'mime' => $mime,
            'size' => $size,
        ];
    }
}
