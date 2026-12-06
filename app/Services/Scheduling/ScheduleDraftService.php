<?php

namespace App\Services\Scheduling;

use App\Enums\RoomBlockSource;
use App\Enums\ScheduleSource;
use App\Enums\ScheduleVersionStatus;
use App\Enums\SessionMode;
use App\Enums\SessionPhase;
use App\Enums\TeachingRole;
use App\Exceptions\DomainException;
use App\Models\Academic\ClassGroup;
use App\Models\Academic\CourseOffering;
use App\Models\Academic\Period;
use App\Models\Lecturer\Lecturer;
use App\Models\Lecturer\TeachingAssignment;
use App\Models\Room\Room;
use App\Models\Room\RoomBlock;
use App\Models\Scheduling\ScheduleSession;
use App\Models\Scheduling\ScheduleVersion;
use App\Services\Account\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Draf jadwal: buat revisi dari versi resmi, ubah penempatan sesi, kunci sesi, cari ruang alternatif.
 * Draf tidak pernah memengaruhi status ruang sampai ditetapkan (B09).
 */
class ScheduleDraftService
{
    public function __construct(
        private ScheduleValidator $validator,
        private AuditLogger $audit,
    ) {}

    /**
     * Versi baru berstatus draf, menyalin seluruh sesi (beserta peserta & pengajar) dari $base bila ada.
     */
    public function create(Period $period, ScheduleSource $source, ?ScheduleVersion $base = null, ?string $label = null): ScheduleVersion
    {
        $normalizedLabel = $this->normalizeLabel($label);

        return DB::transaction(function () use ($period, $source, $base, $normalizedLabel): ScheduleVersion {
            $versionNo = (int) $period->scheduleVersions()->lockForUpdate()->max('version_no') + 1;

            $effectiveFrom = now()->startOfDay()->max($period->start_date);

            if ($period->end_date !== null && $effectiveFrom->greaterThan($period->end_date)) {
                $effectiveFrom = $period->start_date ?? $period->end_date;
            }

            $draft = $period->scheduleVersions()->create([
                'version_no' => $versionNo,
                'status' => ScheduleVersionStatus::Draft,
                'source' => $source,
                'label' => $normalizedLabel,
                'based_on_version_id' => $base?->id,
                'effective_from' => $effectiveFrom->toDateString(),
                'lock_version' => 0,
            ]);

            $period->forceFill(['active_draft_version_id' => $draft->id])->save();

            if ($base !== null) {
                $this->copySessions($base, $draft);
            }

            $this->audit->log('schedule.draft_created', $draft, null, [
                'version_no' => $versionNo,
                'based_on' => $base?->version_no,
                'source' => $source->value,
                'label' => $normalizedLabel,
            ]);

            return $draft;
        });
    }

    /**
     * Perbarui atau hapus label skenario pada draf tanpa membatalkan status tinjauan sesi.
     */
    public function updateLabel(ScheduleVersion $version, ?string $label): ScheduleVersion
    {
        $this->assertDraft($version);

        return DB::transaction(function () use ($version, $label): ScheduleVersion {
            $version = ScheduleVersion::query()->whereKey($version->id)->lockForUpdate()->firstOrFail();
            $this->assertDraft($version);

            $beforeLabel = $version->label;
            $normalizedLabel = $this->normalizeLabel($label);

            $version->forceFill(['label' => $normalizedLabel])->save();

            $this->audit->log(
                'schedule.draft_labeled',
                $version,
                ['label' => $beforeLabel],
                ['label' => $normalizedLabel, 'version_no' => $version->version_no],
            );

            return $version;
        });
    }

    /**
     * Tetapkan versi draf sebagai draf aktif pada periodenya.
     */
    public function activateDraft(ScheduleVersion $version): ScheduleVersion
    {
        $version->loadMissing('period');
        $this->assertDraft($version);

        return DB::transaction(function () use ($version): ScheduleVersion {
            $period = Period::query()->whereKey($version->period_id)->lockForUpdate()->firstOrFail();
            $before = ['active_draft_version_id' => $period->active_draft_version_id];

            $period->forceFill(['active_draft_version_id' => $version->id])->save();

            $this->audit->log('schedule.draft_activated', $version, $before, [
                'active_draft_version_id' => $version->id,
                'version_no' => $version->version_no,
            ]);

            return $version;
        });
    }

    /**
     * Arsipkan draf yang tidak lagi dipakai agar tidak menumpuk di daftar kerja.
     */
    public function archiveDraft(ScheduleVersion $version): ScheduleVersion
    {
        $version->loadMissing('period');
        $this->assertDraft($version);

        return DB::transaction(function () use ($version): ScheduleVersion {
            $period = Period::query()->whereKey($version->period_id)->lockForUpdate()->firstOrFail();
            $version = ScheduleVersion::query()->whereKey($version->id)->lockForUpdate()->firstOrFail();
            $this->assertDraft($version);

            $beforeStatus = $version->status->value;

            $version->forceFill([
                'status' => ScheduleVersionStatus::Archived,
                'lock_version' => $version->lock_version + 1,
            ])->save();

            if ($period->active_draft_version_id === $version->id) {
                $nextActiveId = $period->scheduleVersions()
                    ->whereIn('status', [ScheduleVersionStatus::Draft, ScheduleVersionStatus::Ready])
                    ->whereKeyNot($version->id)
                    ->latest('version_no')
                    ->value('id');

                $period->forceFill(['active_draft_version_id' => $nextActiveId])->save();
            }

            $this->audit->log('schedule.draft_archived', $version, ['status' => $beforeStatus], [
                'status' => ScheduleVersionStatus::Archived->value,
                'version_no' => $version->version_no,
            ]);

            return $version;
        });
    }

    /**
     * Pulihkan draf dari arsip ke daftar kerja sebagai draf biasa.
     *
     * @throws DomainException VERSION_NOT_ARCHIVED
     */
    public function restoreDraft(ScheduleVersion $version): ScheduleVersion
    {
        if ($version->status !== ScheduleVersionStatus::Archived) {
            throw new DomainException('VERSION_NOT_ARCHIVED', 'Hanya draf berstatus arsip yang dapat dipulihkan.');
        }

        return DB::transaction(function () use ($version): ScheduleVersion {
            $period = Period::query()->whereKey($version->period_id)->lockForUpdate()->firstOrFail();
            $version = ScheduleVersion::query()->whereKey($version->id)->lockForUpdate()->firstOrFail();

            if ($version->status !== ScheduleVersionStatus::Archived) {
                throw new DomainException('VERSION_NOT_ARCHIVED', 'Hanya draf berstatus arsip yang dapat dipulihkan.');
            }

            $version->forceFill([
                'status' => ScheduleVersionStatus::Draft,
                'lock_version' => $version->lock_version + 1,
            ])->save();

            $clearedRooms = $version->sessions()
                ->whereNotNull('room_id')
                ->whereDoesntHave('room')
                ->update(['room_id' => null]);

            if ($period->active_draft_version_id === null) {
                $period->forceFill(['active_draft_version_id' => $version->id])->save();
            }

            $after = [
                'status' => ScheduleVersionStatus::Draft->value,
                'version_no' => $version->version_no,
            ];

            if ($clearedRooms > 0) {
                $after['cleared_deleted_room_sessions'] = $clearedRooms;
            }

            $this->audit->log('schedule.draft_restored', $version, ['status' => ScheduleVersionStatus::Archived->value], $after);

            return $version;
        });
    }

    /**
     * Salin seluruh sesi (beserta peserta & pengajar) dari satu versi ke versi lain.
     *
     * @return array<int, int> Peta id sesi asal → id sesi salinan.
     */
    public function copySessions(ScheduleVersion $from, ScheduleVersion $to): array
    {
        $map = [];

        DB::transaction(function () use ($from, $to, &$map): void {
            foreach ($from->sessions()->with(['participants', 'lecturers'])->get() as $session) {
                $copy = $session->replicate(['schedule_version_id']);
                $copy->schedule_version_id = $to->id;
                $copy->save();
                $copy->participants()->sync($session->participants->pluck('id'));
                $copy->lecturers()->sync($session->lecturers->mapWithKeys(fn ($lecturer): array => [$lecturer->id => ['role' => $lecturer->pivot->role]]));
                $map[$session->id] = $copy->id;
            }
        });

        return $map;
    }

    /**
     * Buat draf baru langsung dari penawaran perkuliahan & pembagian SKS semester aktif.
     */
    public function createFromOfferings(Period $period, ScheduleSource $source, ?string $label = null): ScheduleVersion
    {
        $draft = DB::transaction(function () use ($period, $source, $label): ScheduleVersion {
            $draft = $this->create($period, $source, null, $label);
            $this->populateSessionsFromOfferings($period, $draft);

            return $draft;
        });

        $this->validator->validate($draft->fresh());

        return $draft->fresh();
    }

    /**
     * Bangun representasi sesi awal di memori dari penawaran perkuliahan periode (tanpa menulis ke basis data).
     *
     * @return Collection<int, ScheduleSession>
     */
    public function buildVirtualSessionsFromOfferings(Period $period): Collection
    {
        $offerings = $period->courseOfferings()
            ->with(['course', 'classGroup', 'teachingAssignments.lecturer.leadershipTerms'])
            ->orderBy('id')
            ->get();

        $sessions = collect();

        foreach ($offerings as $offering) {
            if ($offering->course === null || $offering->classGroup === null) {
                continue;
            }

            $session = new ScheduleSession([
                'course_offering_id' => $offering->id,
                'title' => $offering->course->name,
                'mode' => SessionMode::Unscheduled,
                'day_of_week' => null,
                'start_minute' => null,
                'end_minute' => null,
                'room_id' => null,
                'phase' => $this->resolveOfferingPhase($offering->teachingAssignments),
                'source_raw' => null,
                'is_locked' => false,
            ]);
            $session->id = $offering->id;
            $session->setRelation('courseOffering', $offering);
            $session->setRelation('participants', collect([$offering->classGroup]));

            $lecturers = $offering->teachingAssignments
                ->sortBy(fn (TeachingAssignment $assignment): array => [
                    $assignment->role === TeachingRole::Lead ? 0 : 1,
                    $assignment->id,
                ])
                ->filter(fn (TeachingAssignment $assignment): bool => $assignment->lecturer !== null)
                ->unique('lecturer_id')
                ->map(function (TeachingAssignment $assignment) use ($session): Lecturer {
                    $lecturer = clone $assignment->lecturer;
                    $lecturer->setRelation(
                        'pivot',
                        Pivot::fromAttributes($session, ['role' => $assignment->role->value], 'session_lecturers', true),
                    );

                    return $lecturer;
                })
                ->values();

            $session->setRelation('lecturers', $lecturers);
            $sessions->push($session);
        }

        return $sessions;
    }

    /**
     * Isi sesi awal (belum terjadwal) ke draf dari penawaran perkuliahan periode.
     *
     * @return array<int, int> Peta id penawaran → id sesi yang dibuat.
     */
    public function populateSessionsFromOfferings(Period $period, ScheduleVersion $draft): array
    {
        $map = [];

        DB::transaction(function () use ($period, $draft, &$map): void {
            $offerings = $period->courseOfferings()
                ->with(['course', 'classGroup', 'teachingAssignments'])
                ->orderBy('id')
                ->get();

            foreach ($offerings as $offering) {
                if ($offering->course === null || $offering->classGroup === null) {
                    continue;
                }

                $session = $draft->sessions()->create([
                    'course_offering_id' => $offering->id,
                    'title' => $offering->course->name,
                    'mode' => SessionMode::Unscheduled,
                    'day_of_week' => null,
                    'start_minute' => null,
                    'end_minute' => null,
                    'room_id' => null,
                    'phase' => $this->resolveOfferingPhase($offering->teachingAssignments),
                    'is_locked' => false,
                ]);

                $session->participants()->sync([$offering->class_group_id]);

                $lecturerSync = $offering->teachingAssignments
                    ->sortBy(fn (TeachingAssignment $assignment): array => [
                        $assignment->role === TeachingRole::Lead ? 0 : 1,
                        $assignment->id,
                    ])
                    ->unique('lecturer_id')
                    ->mapWithKeys(fn (TeachingAssignment $assignment): array => [
                        $assignment->lecturer_id => ['role' => $assignment->role->value],
                    ])
                    ->all();

                $session->lecturers()->sync($lecturerSync);
                $map[$offering->id] = $session->id;
            }
        });

        return $map;
    }

    /**
     * Ubah hari/jam/ruang/mode sesi draf. Sesi terkunci tidak bisa diubah; draf diperiksa ulang setelahnya.
     *
     * @param  array{mode: string, day_of_week?: int|null, start_minute?: int|null, end_minute?: int|null, room_id?: int|null}  $data
     */
    public function updateSession(ScheduleSession $session, array $data, ?string $note = null): ScheduleSession
    {
        $session->loadMissing('version');
        $this->assertDraft($session->version);

        if ($session->is_locked) {
            throw new DomainException('SESSION_LOCKED', 'Sesi ini dikunci. Buka kunci dulu sebelum mengubah penempatan.');
        }

        $mode = SessionMode::from($data['mode']);
        $isUnscheduled = $mode === SessionMode::Unscheduled;

        if (! $isUnscheduled && isset($data['day_of_week']) && ! in_array((int) $data['day_of_week'], config('sicma.scheduler.days'), true)) {
            throw new DomainException('INVALID_TEACHING_DAY', 'Perkuliahan hanya boleh dijadwalkan Senin–Jumat.');
        }

        $fridayBreak = config('sicma.scheduler.friday_break', ['start' => 720, 'end' => 790]);
        if (! $isUnscheduled && (int) ($data['day_of_week'] ?? 0) === 5
            && isset($data['start_minute'], $data['end_minute'])
            && (int) $data['start_minute'] < $fridayBreak['end'] && (int) $data['end_minute'] > $fridayBreak['start']) {
            throw new DomainException('FRIDAY_BREAK_CONFLICT', 'Pada hari Jumat pukul 12.00–13.10 tidak ada perkuliahan.');
        }

        DB::transaction(function () use ($session, $data, $mode, $isUnscheduled, $note): void {
            $before = $session->only(['mode', 'day_of_week', 'start_minute', 'end_minute', 'room_id']);

            $session->forceFill([
                'mode' => $mode,
                'day_of_week' => $isUnscheduled ? null : ($data['day_of_week'] ?? null),
                'start_minute' => $isUnscheduled ? null : ($data['start_minute'] ?? null),
                'end_minute' => $isUnscheduled ? null : ($data['end_minute'] ?? null),
                'room_id' => $mode === SessionMode::Offline ? ($data['room_id'] ?? null) : null,
            ])->save();

            $session->version->increment('lock_version');

            $this->audit->log('schedule.session_updated', $session, $before, $session->only(['mode', 'day_of_week', 'start_minute', 'end_minute', 'room_id']), $note);
        });

        $this->validator->validate($session->version->fresh());

        return $session;
    }

    public function toggleLock(ScheduleSession $session): ScheduleSession
    {
        $session->loadMissing('version');
        $this->assertDraft($session->version);

        $session->forceFill(['is_locked' => ! $session->is_locked])->save();
        $session->version->increment('lock_version');

        return $session;
    }

    /**
     * Gabungkan sesi sumber ke sesi target pada draf yang sama, lalu hapus sesi sumber.
     */
    public function mergeSessions(ScheduleSession $source, ScheduleSession $target, ?string $note = null): ScheduleSession
    {
        $source->loadMissing(['version', 'participants', 'lecturers']);
        $target->loadMissing(['version', 'participants', 'lecturers']);

        if ($source->schedule_version_id !== $target->schedule_version_id) {
            throw new DomainException('VERSION_CONFLICT', 'Kedua sesi harus berada pada draf yang sama.');
        }

        if ($source->id === $target->id) {
            throw new DomainException('DATA_INCOMPLETE', 'Pilih sesi tujuan yang berbeda untuk penggabungan.');
        }

        $this->assertDraft($target->version);

        if ($source->is_locked || $target->is_locked) {
            throw new DomainException('SESSION_LOCKED', 'Sesi yang terkunci tidak dapat digabung. Buka kunci terlebih dahulu.');
        }

        DB::transaction(function () use ($source, $target, $note): void {
            $before = [
                'source_session_id' => $source->id,
                'source_title' => $source->title,
                'source_participants' => $source->participants->pluck('name')->values()->all(),
                'target_participants' => $target->participants->pluck('name')->values()->all(),
            ];

            $target->participants()->syncWithoutDetaching($source->participants->modelKeys());

            if ($target->lecturers->isEmpty() && $source->lecturers->isNotEmpty()) {
                $target->lecturers()->sync(
                    $source->lecturers->mapWithKeys(fn ($lecturer): array => [
                        $lecturer->id => ['role' => $lecturer->pivot->role],
                    ])->all(),
                );
            }

            if ($source->mode !== SessionMode::Unscheduled
                && $target->mode !== SessionMode::Unscheduled
                && $source->day_of_week !== null
                && $source->day_of_week === $target->day_of_week
                && $source->start_minute !== null
                && $source->start_minute === $target->start_minute
                && $source->end_minute !== null
                && ($target->end_minute === null || $source->end_minute > $target->end_minute)) {
                $target->end_minute = $source->end_minute;
                $target->save();
            }

            $source->delete();
            $target->version->increment('lock_version');

            $this->audit->log(
                'schedule.session_merged',
                $target,
                $before,
                [
                    'target_session_id' => $target->id,
                    'participants' => $target->participants()->pluck('name')->values()->all(),
                ],
                $note,
            );
        });

        $this->validator->validate($target->version->fresh());

        return $target->fresh(['participants', 'lecturers', 'room', 'courseOffering.course']);
    }

    /**
     * Tambahkan kelas peserta ke sesi draf (untuk kuliah bersama / kelas mengulang).
     */
    public function attachParticipant(ScheduleSession $session, ClassGroup $participant, ?string $note = null): ScheduleSession
    {
        $session->loadMissing(['version', 'participants']);
        $this->assertDraft($session->version);

        if ($session->is_locked) {
            throw new DomainException('SESSION_LOCKED', 'Sesi ini dikunci. Buka kunci dulu sebelum mengubah peserta.');
        }

        DB::transaction(function () use ($session, $participant, $note): void {
            $before = ['participants' => $session->participants->pluck('name')->values()->all()];

            $session->participants()->syncWithoutDetaching([$participant->id]);
            $session->version->increment('lock_version');

            $this->audit->log(
                'schedule.participant_attached',
                $session,
                $before,
                [
                    'participant_id' => $participant->id,
                    'participant_name' => $participant->name,
                    'participants' => $session->participants()->pluck('name')->values()->all(),
                ],
                $note,
            );
        });

        $this->validator->validate($session->version->fresh());

        return $session->fresh(['participants', 'lecturers', 'room', 'courseOffering.course']);
    }

    /**
     * Pisahkan satu kelas peserta dari sesi gabungan; buat sesi belum terjadwal terpisah bila kelas belum punya sesi dengan MK sama.
     */
    public function splitParticipant(ScheduleSession $session, ClassGroup $participant, ?string $note = null): ?ScheduleSession
    {
        $session->loadMissing(['version', 'participants', 'lecturers', 'courseOffering']);
        $this->assertDraft($session->version);

        if ($session->is_locked) {
            throw new DomainException('SESSION_LOCKED', 'Sesi ini dikunci. Buka kunci dulu sebelum memisah peserta.');
        }

        if ($session->participants->count() <= 1) {
            throw new DomainException('DATA_INCOMPLETE', 'Sesi hanya memiliki satu peserta sehingga tidak dapat dipisah.');
        }

        if (! $session->participants->contains('id', $participant->id)) {
            throw new DomainException('DATA_INCOMPLETE', 'Kelas tersebut tidak terdaftar sebagai peserta pada sesi ini.');
        }

        $created = DB::transaction(function () use ($session, $participant, $note): ?ScheduleSession {
            $originCourseId = $session->courseOffering?->course_id;
            $originOfferingId = $session->course_offering_id;
            $originBelongedToSplitParticipant = $session->courseOffering !== null
                && $session->courseOffering->class_group_id === $participant->id;

            $session->participants()->detach($participant->id);

            if ($originBelongedToSplitParticipant && $originCourseId !== null) {
                $remainingParticipantIds = $session->participants()->pluck('class_groups.id');
                $replacementOfferingId = CourseOffering::query()
                    ->where('period_id', $session->version->period_id)
                    ->where('course_id', $originCourseId)
                    ->whereIn('class_group_id', $remainingParticipantIds)
                    ->value('id');

                $session->forceFill(['course_offering_id' => $replacementOfferingId])->save();
            }

            $normalizedTitle = Str::lower(Str::squish($session->title));
            $alreadyInOtherSession = $session->version->sessions()
                ->whereKeyNot($session->id)
                ->whereHas('participants', fn ($query) => $query->whereKey($participant->id))
                ->get(['id', 'title', 'phase'])
                ->contains(fn (ScheduleSession $other): bool => Str::lower(Str::squish($other->title)) === $normalizedTitle
                    && $this->phasesOverlap($session->phase, $other->phase));

            $created = null;
            if (! $alreadyInOtherSession) {
                $offeringId = $originBelongedToSplitParticipant ? $originOfferingId : $session->course_offering_id;
                if ($originCourseId !== null) {
                    $matchingOffering = CourseOffering::query()
                        ->where('period_id', $session->version->period_id)
                        ->where('course_id', $originCourseId)
                        ->where('class_group_id', $participant->id)
                        ->first();
                    if ($matchingOffering !== null) {
                        $offeringId = $matchingOffering->id;
                    }
                }

                $created = $session->version->sessions()->create([
                    'course_offering_id' => $offeringId,
                    'title' => $session->title,
                    'mode' => SessionMode::Unscheduled,
                    'day_of_week' => null,
                    'start_minute' => null,
                    'end_minute' => null,
                    'room_id' => null,
                    'phase' => $session->phase,
                    'source_file' => $session->source_file,
                    'source_row' => $session->source_row,
                    'source_raw' => $session->source_raw,
                ]);

                $created->participants()->sync([$participant->id]);

                if ($session->lecturers->isNotEmpty()) {
                    $created->lecturers()->sync(
                        $session->lecturers->mapWithKeys(fn ($lecturer): array => [
                            $lecturer->id => ['role' => $lecturer->pivot->role],
                        ])->all(),
                    );
                }
            }

            $session->version->increment('lock_version');

            $this->audit->log(
                'schedule.session_split',
                $session,
                ['detached_participant' => $participant->name],
                [
                    'created_session_id' => $created?->id,
                    'remaining_participants' => $session->participants()->pluck('name')->values()->all(),
                ],
                $note,
            );

            return $created;
        });

        $this->validator->validate($session->version->fresh());

        return $created;
    }

    /**
     * Sesi tidak terkunci pada draf yang sama yang dapat menjadi tujuan penggabungan.
     *
     * @return Collection<int, ScheduleSession>
     */
    public function mergeCandidates(ScheduleSession $session): Collection
    {
        $session->loadMissing(['lecturers']);
        $normalizedTitle = Str::lower(Str::squish($session->title));
        $leadIds = $session->lecturers
            ->filter(fn ($lecturer): bool => ($lecturer->pivot->role ?? '') === 'lead')
            ->pluck('id');

        return ScheduleSession::query()
            ->where('schedule_version_id', $session->schedule_version_id)
            ->whereKeyNot($session->id)
            ->where('is_locked', false)
            ->with(['participants', 'lecturers', 'room'])
            ->get()
            ->sortBy(function (ScheduleSession $candidate) use ($normalizedTitle, $leadIds): array {
                $sameTitle = Str::lower(Str::squish($candidate->title)) === $normalizedTitle;
                $candidateLeads = $candidate->lecturers
                    ->filter(fn ($lecturer): bool => ($lecturer->pivot->role ?? '') === 'lead')
                    ->pluck('id');
                $sharedLead = $leadIds->isNotEmpty() && $leadIds->intersect($candidateLeads)->isNotEmpty();

                $tier = match (true) {
                    $sameTitle && $sharedLead => 0,
                    $sameTitle => 1,
                    default => 2,
                };

                return [$tier, Str::lower($candidate->title), $candidate->day_of_week ?? 99, $candidate->start_minute ?? 9999, $candidate->id];
            })
            ->values();
    }

    /**
     * Ruang luring yang kosong pada hari & jam sesi di draf yang sama dan cukup untuk pesertanya.
     *
     * @return Collection<int, Room>
     */
    public function alternativeRooms(ScheduleSession $session): Collection
    {
        if ($session->day_of_week === null || $session->start_minute === null || $session->end_minute === null) {
            return collect();
        }

        $session->loadMissing(['participants', 'version.period.calendarExceptions']);

        $occupied = ScheduleSession::query()
            ->where('schedule_version_id', $session->schedule_version_id)
            ->whereKeyNot($session->id)
            ->where('mode', SessionMode::Offline)
            ->where('day_of_week', $session->day_of_week)
            ->when($session->phase !== SessionPhase::Full, fn ($query) => $query->whereIn('phase', [SessionPhase::Full, $session->phase]))
            ->where('start_minute', '<', $session->end_minute)
            ->where('end_minute', '>', $session->start_minute)
            ->whereNotNull('room_id')
            ->pluck('room_id')
            ->merge($this->externallyOccupiedRoomIds($session))
            ->unique();

        $students = $session->participants->pluck('student_count');
        $needed = $students->contains(null) ? null : $students->sum();

        return Room::query()
            ->with('building')
            ->where('is_active', true)
            ->whereNotIn('id', $occupied)
            ->when($needed !== null, fn ($query) => $query->where(fn ($query) => $query->whereNull('capacity')->orWhere('capacity', '>=', $needed)))
            ->get()
            ->sortBy('name', SORT_NATURAL)
            ->values();
    }

    /**
     * @return Collection<int, int>
     */
    private function externallyOccupiedRoomIds(ScheduleSession $session): Collection
    {
        $version = $session->version;
        $period = $version?->period;

        if ($version === null || $period === null || $period->start_date === null || $period->end_date === null) {
            return collect();
        }

        $from = CarbonImmutable::parse($version->effective_from->toDateString())->max(CarbonImmutable::parse($period->start_date->toDateString()));
        $to = CarbonImmutable::parse(($version->effective_to ?? $period->end_date)->toDateString())->min(CarbonImmutable::parse($period->end_date->toDateString()));

        if ($from->greaterThan($to)) {
            return collect();
        }

        $holidays = $period->calendarExceptions->map(fn ($exception): string => $exception->date->toDateString())->all();
        $blocks = RoomBlock::query()
            ->active()
            ->whereIn('source_type', [RoomBlockSource::Reservation, RoomBlockSource::Closure])
            ->overlapping($from->startOfDay(), $to->endOfDay())
            ->get();

        $occupied = collect();

        foreach ($blocks as $block) {
            for ($date = CarbonImmutable::instance($block->start_at)->startOfDay()->max($from); $date->lessThanOrEqualTo($to) && $date->lessThan($block->end_at); $date = $date->addDay()) {
                if ($date->dayOfWeekIso !== $session->day_of_week || in_array($date->toDateString(), $holidays, true)) {
                    continue;
                }

                if ($session->phase === SessionPhase::BeforeUts && $period->uts_start !== null && $date->greaterThanOrEqualTo($period->uts_start)) {
                    continue;
                }

                if ($session->phase === SessionPhase::AfterUts && $period->uts_end !== null && $date->lessThanOrEqualTo($period->uts_end)) {
                    continue;
                }

                $blockStart = $block->start_at->lessThan($date)
                    ? 0
                    : $block->start_at->hour * 60 + $block->start_at->minute;
                $blockEnd = $block->end_at->greaterThanOrEqualTo($date->addDay())
                    ? 1440
                    : min(1440, $block->end_at->hour * 60 + $block->end_at->minute + ($block->end_at->second > 0 ? 1 : 0));

                if ($blockEnd > $blockStart && $blockStart < $session->end_minute && $blockEnd > $session->start_minute) {
                    $occupied->push($block->room_id);
                    break;
                }
            }
        }

        return $occupied;
    }

    /**
     * Sinkronkan dosen dan fase pada sesi draf yang terhubung ke penawaran mata kuliah tertentu.
     *
     * @param  iterable<int|string>  $offeringIds
     */
    public function syncOfferings(Period $period, iterable $offeringIds): void
    {
        $ids = collect($offeringIds)->filter()->unique()->values()->all();
        if (empty($ids)) {
            return;
        }

        $drafts = $period->scheduleVersions()
            ->whereIn('status', [ScheduleVersionStatus::Draft, ScheduleVersionStatus::Ready])
            ->get();

        if ($drafts->isEmpty()) {
            return;
        }

        $offerings = CourseOffering::query()
            ->whereIn('id', $ids)
            ->with('teachingAssignments')
            ->get()
            ->keyBy('id');

        if ($offerings->isEmpty()) {
            return;
        }

        foreach ($drafts as $draft) {
            $sessions = $draft->sessions()
                ->whereIn('course_offering_id', $offerings->modelKeys())
                ->get();

            if ($sessions->isEmpty()) {
                continue;
            }

            $modified = false;
            $sessionsByOffering = $sessions->groupBy('course_offering_id');

            foreach ($sessionsByOffering as $offeringId => $offeringSessions) {
                $offering = $offerings->get($offeringId);
                if (! $offering) {
                    continue;
                }

                $assignments = $offering->teachingAssignments;
                $isSingleSession = $offeringSessions->count() === 1;

                foreach ($offeringSessions as $session) {
                    if ($isSingleSession) {
                        $targetPhase = $this->resolveOfferingPhase($assignments);

                        if ($session->phase !== $targetPhase) {
                            $session->phase = $targetPhase;
                            $session->save();
                            $modified = true;
                        }
                    }

                    $team = $assignments->filter(fn (TeachingAssignment $assignment): bool => $session->phase === SessionPhase::Full
                        || $assignment->phase === SessionPhase::Full
                        || $session->phase === $assignment->phase
                    );

                    $syncResult = $session->lecturers()->sync($team->mapWithKeys(fn (TeachingAssignment $assignment): array => [
                        $assignment->lecturer_id => ['role' => $assignment->role->value],
                    ])->all());

                    if ($syncResult['attached'] !== [] || $syncResult['detached'] !== [] || $syncResult['updated'] !== []) {
                        $modified = true;
                    }
                }
            }

            if ($modified) {
                $draft->increment('lock_version');
                $this->validator->validate($draft->fresh());
            }
        }
    }

    /**
     * @param  Collection<int, TeachingAssignment>  $assignments
     */
    private function resolveOfferingPhase(Collection $assignments): SessionPhase
    {
        if ($assignments->isEmpty()) {
            return SessionPhase::Full;
        }

        $uniquePhases = $assignments->pluck('phase')->unique()->values();

        return $uniquePhases->count() === 1 ? $uniquePhases->first() : SessionPhase::Full;
    }

    private function phasesOverlap(SessionPhase $a, SessionPhase $b): bool
    {
        return $a === SessionPhase::Full || $b === SessionPhase::Full || $a === $b;
    }

    private function assertDraft(ScheduleVersion $version): void
    {
        if (! in_array($version->status, [ScheduleVersionStatus::Draft, ScheduleVersionStatus::Ready], true)) {
            throw new DomainException('INVALID_STATUS_TRANSITION', 'Jadwal resmi tidak diubah langsung. Buat draf revisi lebih dulu.');
        }
    }

    private function normalizeLabel(?string $label): ?string
    {
        if ($label === null) {
            return null;
        }

        $normalized = trim($label);

        if ($normalized === '') {
            return null;
        }

        return mb_substr($normalized, 0, 120);
    }
}
