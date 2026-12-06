<?php

namespace App\Services\Scheduling;

use App\Enums\IssueSeverity;
use App\Enums\LecturerProfileStatus;
use App\Enums\RoomBlockSource;
use App\Enums\SessionMode;
use App\Enums\SessionPhase;
use App\Models\Academic\ClassGroup;
use App\Models\Academic\CourseOffering;
use App\Models\Academic\Period;
use App\Models\Lecturer\Lecturer;
use App\Models\Lecturer\LecturerAvailability;
use App\Models\Room\RoomBlock;
use App\Models\Scheduling\ScheduleIssue;
use App\Models\Scheduling\ScheduleSession;
use App\Models\Scheduling\ScheduleVersion;
use App\Models\User\AuditLog;
use App\Services\Academic\TeachingLoadService;
use App\Services\Account\AuditLogger;
use App\Support\Wita;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Memeriksa draf jadwal dan menyimpan "masalah wajib" (error) serta peringatan ke schedule_issues.
 *
 * Masalah wajib: bentrok ruang/dosen/kelas, pimpinan hari Kamis (B11), sesi tanpa waktu atau ruang,
 * bentrok dengan reservasi aktif (B10), dan beban melebihi batas maksimum dosen.
 */
class ScheduleValidator
{
    public function __construct(
        private ScheduleBlockBuilder $blocks,
        private TeachingLoadService $teachingLoads,
        private PhpScheduleSolver $solver,
    ) {}

    /**
     * Periksa ulang seluruh draf; masalah lama yang belum diselesaikan diganti hasil terbaru.
     *
     * @return Collection<int, ScheduleIssue>
     */
    public function validate(ScheduleVersion $version): Collection
    {
        $version->loadMissing([
            'period.calendarExceptions',
            'sessions.room',
            'sessions.participants',
            'sessions.lecturers.leadershipTerms',
            'sessions.lecturers.loadTargets',
            'sessions.courseOffering.course',
        ]);

        $findings = collect()
            ->merge($this->sourceConsistency($version))
            ->merge($this->incomplete($version->sessions))
            ->merge($this->conflicts($version->sessions))
            ->merge($this->classDailyLoad($version->sessions))
            ->merge($this->leadershipThursday($version))
            ->merge($this->availability($version))
            ->merge($this->capacity($version->sessions))
            ->merge($this->unverifiedLecturers($version->sessions))
            ->merge($this->teamSize($version->sessions))
            ->merge($this->jointSuggestions($version->sessions))
            ->merge($this->lecturerLoad($version))
            ->merge($this->reservationConflicts($version));

        if ($version->allow_conflicts) {
            $toleratedCodes = ['ROOM_CONFLICT', 'LECTURER_CONFLICT', 'LOAD_EXCEEDED'];
            $findings = $findings->map(function (array $finding) use ($toleratedCodes): array {
                if ($finding['severity'] === IssueSeverity::Error && in_array($finding['code'], $toleratedCodes, true)) {
                    $finding['severity'] = IssueSeverity::Warning;
                }

                return $finding;
            });
        }

        return DB::transaction(function () use ($version, $findings): Collection {
            $version->issues()->whereNull('resolved_at')->delete();

            $issues = $findings->map(fn (array $finding): ScheduleIssue => $version->issues()->create($finding));
            app(AuditLogger::class)->log('schedule.checked', $version, null, [
                'lock_version' => (int) $version->lock_version,
                'errors' => $issues->where('severity', IssueSeverity::Error)->count(),
                'warnings' => $issues->where('severity', IssueSeverity::Warning)->count(),
            ]);

            return $issues;
        });
    }

    /** @return array{checked_at: mixed, current: bool, ready: bool, errors: int, warnings: int, label: string} */
    public function reviewStatus(ScheduleVersion $version): array
    {
        $check = AuditLog::query()->where('auditable_type', $version->getMorphClass())
            ->where('auditable_id', $version->id)->where('action', 'schedule.checked')->latest('id')->first();
        $current = $check !== null && (int) ($check->after['lock_version'] ?? -1) === (int) $version->lock_version;
        $errors = $version->issues()->whereNull('resolved_at')->where('severity', IssueSeverity::Error)->count();
        $warnings = $version->issues()->whereNull('resolved_at')->where('severity', IssueSeverity::Warning)->count();

        return [
            'checked_at' => $check?->created_at,
            'current' => $current,
            'ready' => $current && $errors === 0,
            'errors' => $errors,
            'warnings' => $warnings,
            'label' => ! $current ? ($check ? 'Perlu diperiksa ulang' : 'Belum diperiksa')
                : ($errors > 0 ? 'Perlu diperbaiki' : ($warnings > 0 ? 'Siap dengan peringatan' : 'Siap ditetapkan')),
        ];
    }

    /**
     * Evaluasi status pemeriksaan beberapa versi sekaligus dalam dua query (tanpa N+1).
     *
     * @param  Collection<int, ScheduleVersion>  $versions
     * @return array<int, array{checked_at: mixed, current: bool, ready: bool, errors: int, warnings: int, label: string}>
     */
    public function reviewStatusMany(Collection $versions): array
    {
        if ($versions->isEmpty()) {
            return [];
        }

        $ids = $versions->modelKeys();
        $morphClass = $versions->first()->getMorphClass();

        $latestChecks = AuditLog::query()
            ->where('auditable_type', $morphClass)
            ->whereIn('auditable_id', $ids)
            ->where('action', 'schedule.checked')
            ->latest('id')
            ->get()
            ->unique('auditable_id')
            ->keyBy('auditable_id');

        $issueCounts = ScheduleIssue::query()
            ->whereIn('schedule_version_id', $ids)
            ->whereNull('resolved_at')
            ->selectRaw('schedule_version_id, severity, count(*) as total')
            ->groupBy('schedule_version_id', 'severity')
            ->get()
            ->groupBy('schedule_version_id');

        $statuses = [];

        foreach ($versions as $version) {
            $check = $latestChecks->get($version->id);
            $current = $check !== null && (int) ($check->after['lock_version'] ?? -1) === (int) $version->lock_version;
            $versionCounts = $issueCounts->get($version->id, collect());
            $errors = (int) ($versionCounts->first(fn (ScheduleIssue $row): bool => $row->severity === IssueSeverity::Error)?->total ?? 0);
            $warnings = (int) ($versionCounts->first(fn (ScheduleIssue $row): bool => $row->severity === IssueSeverity::Warning)?->total ?? 0);

            $statuses[$version->id] = [
                'checked_at' => $check?->created_at,
                'current' => $current,
                'ready' => $current && $errors === 0,
                'errors' => $errors,
                'warnings' => $warnings,
                'label' => ! $current ? ($check ? 'Perlu diperiksa ulang' : 'Belum diperiksa')
                    : ($errors > 0 ? 'Perlu diperbaiki' : ($warnings > 0 ? 'Siap dengan peringatan' : 'Siap ditetapkan')),
            ];
        }

        return $statuses;
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function sourceConsistency(ScheduleVersion $version): Collection
    {
        $findings = collect();

        if ($version->period->start_date === null || $version->period->end_date === null) {
            $findings->push($this->finding('PERIOD_CALENDAR_MISSING', IssueSeverity::Error, [], 'Tanggal mulai dan akhir semester belum lengkap. Lengkapi kalender sebelum menetapkan jadwal.'));
        }
        if ($version->sessions->contains(fn (ScheduleSession $session): bool => $session->phase !== SessionPhase::Full)
            && ($version->period->uts_start === null || $version->period->uts_end === null || $version->period->uts_end->lessThan($version->period->uts_start))) {
            $findings->push($this->finding('UTS_CALENDAR_MISSING', IssueSeverity::Error, [], 'Lengkapi rentang UTS yang valid sebelum memakai pembagian sesi sebelum/setelah UTS.'));
        }

        foreach ($version->sessions as $session) {
            $sourceSks = $session->source_raw['sks'] ?? null;
            $course = $session->courseOffering?->course;
            if (is_numeric($sourceSks) && $course !== null && (int) $sourceSks !== $course->sks) {
                $findings->push($this->finding('SOURCE_SKS_CONFLICT', IssueSeverity::Error, [$session->id], "{$course->code}: sumber memuat {$sourceSks} SKS, sedangkan master memuat {$course->sks} SKS. Periksa data sumber sebelum menetapkan jadwal."));
            }
        }

        return $findings;
    }

    /**
     * @param  Collection<int, ScheduleSession>  $sessions
     * @return Collection<int, array<string, mixed>>
     */
    private function incomplete(Collection $sessions): Collection
    {
        return $sessions->flatMap(function (ScheduleSession $session): array {
            $label = $this->label($session);

            if ($session->mode === SessionMode::Unscheduled || $session->day_of_week === null || $session->start_minute === null || $session->end_minute === null) {
                $raw = $session->source_raw['waktu'] ?? null;

                return [$this->finding('SESSION_WITHOUT_TIME', IssueSeverity::Error, [$session->id], "{$label} belum punya hari dan jam".($raw ? " (\"{$raw}\")" : '').'.')];
            }

            if ($session->end_minute <= $session->start_minute) {
                return [$this->finding('SESSION_WITHOUT_TIME', IssueSeverity::Error, [$session->id], "{$label}: jam selesai harus setelah jam mulai.")];
            }

            if (! in_array($session->day_of_week, config('sicma.scheduler.days'), true)) {
                return [$this->finding('TEACHING_DAY_NOT_ALLOWED', IssueSeverity::Error, [$session->id], "{$label}: perkuliahan hanya boleh dijadwalkan Senin–Jumat.")];
            }

            $fridayBreak = config('sicma.scheduler.friday_break', ['start' => 720, 'end' => 790]);
            if ($session->day_of_week === 5 && $session->start_minute < $fridayBreak['end'] && $session->end_minute > $fridayBreak['start']) {
                return [$this->finding('FRIDAY_BREAK_CONFLICT', IssueSeverity::Error, [$session->id], "{$label}: pada hari Jumat pukul 12.00–13.10 tidak ada perkuliahan.")];
            }

            if ($session->mode === SessionMode::Offline && $session->room_id === null) {
                return [$this->finding('SESSION_WITHOUT_ROOM', IssueSeverity::Error, [$session->id], "{$label} luring belum punya ruang.")];
            }

            if ($session->mode === SessionMode::Offline && ($session->room === null || ! $session->room->is_active)) {
                $roomReason = $session->room !== null
                    ? "ruang {$session->room->name} tidak aktif"
                    : 'ruang yang dipilih sudah dihapus';

                return [$this->finding('ROOM_UNAVAILABLE', IssueSeverity::Error, [$session->id], "{$label}: {$roomReason}. Pilih ruang aktif lain di draf.")];
            }

            return [];
        });
    }

    /**
     * Bentrok ruang (hanya luring), dosen, dan kelas untuk sesi pada hari yang sama dengan jam beririsan (B03).
     *
     * @param  Collection<int, ScheduleSession>  $sessions
     * @return Collection<int, array<string, mixed>>
     */
    private function conflicts(Collection $sessions): Collection
    {
        $timed = $sessions->filter(fn (ScheduleSession $session): bool => $session->day_of_week !== null
            && $session->start_minute !== null
            && $session->end_minute !== null
            && $session->mode !== SessionMode::Unscheduled)->values();

        $findings = collect();

        foreach ($timed->groupBy('day_of_week') as $day => $daySessions) {
            $daySessions = $daySessions->sortBy('start_minute')->values();

            foreach ($daySessions as $i => $a) {
                foreach ($daySessions->slice($i + 1) as $b) {
                    if ($b->start_minute >= $a->end_minute) {
                        break;
                    }

                    if (! $this->phasesOverlap($a->phase, $b->phase)) {
                        continue;
                    }

                    $when = Wita::dayName((int) $day).' '.$this->clock(max($a->start_minute, $b->start_minute)).'–'.$this->clock(min($a->end_minute, $b->end_minute)).' WITA';

                    if ($a->blocksRoom() && $b->blocksRoom() && $a->room_id === $b->room_id) {
                        $roomName = $a->room?->name ?? "Ruang #{$a->room_id}";
                        $findings->push($this->finding('ROOM_CONFLICT', IssueSeverity::Error, [$a->id, $b->id], "{$roomName} dipakai dua sesi pada {$when}: {$this->label($a)} dan {$this->label($b)}."));
                    }

                    $sharedLecturers = $a->lecturers->pluck('id')->intersect($b->lecturers->pluck('id'));
                    foreach ($sharedLecturers as $lecturerId) {
                        $name = $a->lecturers->firstWhere('id', $lecturerId)->name;
                        $findings->push($this->finding('LECTURER_CONFLICT', IssueSeverity::Error, [$a->id, $b->id], "{$name} mengajar dua sesi pada {$when}."));
                    }

                    $sharedClasses = $a->participants->pluck('id')->intersect($b->participants->pluck('id'));
                    foreach ($sharedClasses as $classGroupId) {
                        $classGroup = $a->participants->firstWhere('id', $classGroupId);
                        if ($classGroup !== null && $classGroup->isRepeat()) {
                            continue;
                        }

                        $name = $classGroup?->name ?? 'Kelas';
                        $findings->push($this->finding('CLASS_CONFLICT', IssueSeverity::Error, [$a->id, $b->id], "{$name} punya dua sesi pada {$when}."));
                    }
                }
            }
        }

        return $findings;
    }

    /**
     * Beban mata kuliah harian per kelas pada dunia Sebelum/Setelah UTS (kelas mengulang & pilihan dikecualikan).
     *
     * @param  Collection<int, ScheduleSession>  $sessions
     * @return Collection<int, array<string, mixed>>
     */
    private function classDailyLoad(Collection $sessions): Collection
    {
        $scheduled = $sessions->filter(fn (ScheduleSession $session): bool => $session->mode !== SessionMode::Unscheduled
            && $session->day_of_week !== null
            && $session->start_minute !== null
            && $session->end_minute !== null);

        if ($scheduled->isEmpty()) {
            return collect();
        }

        $maxPerDay = max(1, (int) config('sicma.scheduler.max_sessions_per_class_per_day', 3));
        $idealPerDay = max(1, (int) config('sicma.scheduler.ideal_sessions_per_class_per_day', 2));

        /** @var array<int, array<int, array{class: ClassGroup, worlds: array{before: array<int, int>, after: array<int, int>}}>> $byClassAndDay */
        $byClassAndDay = [];

        foreach ($scheduled as $session) {
            $worlds = match ($session->phase) {
                SessionPhase::BeforeUts => ['before'],
                SessionPhase::AfterUts => ['after'],
                SessionPhase::Full => ['before', 'after'],
            };

            $day = (int) $session->day_of_week;

            foreach ($session->participants->unique('id') as $participant) {
                if ($participant->isExemptFromDailyLimit()) {
                    continue;
                }

                $classId = $participant->id;

                if (! isset($byClassAndDay[$classId][$day])) {
                    $byClassAndDay[$classId][$day] = [
                        'class' => $participant,
                        'worlds' => ['before' => [], 'after' => []],
                    ];
                }

                foreach ($worlds as $world) {
                    $byClassAndDay[$classId][$day]['worlds'][$world][$session->id] = $session->id;
                }
            }
        }

        $findings = collect();

        foreach ($byClassAndDay as $days) {
            foreach ($days as $day => $entry) {
                $className = $entry['class']->name;
                $dayName = Wita::dayName($day);

                $exceedingIds = [];
                $exceedingMax = 0;
                $highIds = [];
                $highMax = 0;

                foreach ($entry['worlds'] as $sessionIds) {
                    $count = count($sessionIds);

                    if ($count > $maxPerDay) {
                        $exceedingMax = max($exceedingMax, $count);
                        foreach ($sessionIds as $id) {
                            $exceedingIds[$id] = $id;
                        }
                    } elseif ($count > $idealPerDay) {
                        $highMax = max($highMax, $count);
                        foreach ($sessionIds as $id) {
                            $highIds[$id] = $id;
                        }
                    }
                }

                if ($exceedingMax > 0) {
                    $sortedIds = array_values($exceedingIds);
                    sort($sortedIds);

                    $findings->push($this->finding(
                        'CLASS_DAILY_LIMIT_EXCEEDED',
                        IssueSeverity::Error,
                        $sortedIds,
                        "{$className} memiliki {$exceedingMax} mata kuliah pada hari {$dayName} WITA (batas maksimal {$maxPerDay} MK/hari).",
                    ));

                    continue;
                }

                if ($highMax > 0) {
                    $sortedIds = array_values($highIds);
                    sort($sortedIds);

                    $findings->push($this->finding(
                        'CLASS_DAILY_LOAD_HIGH',
                        IssueSeverity::Warning,
                        $sortedIds,
                        "{$className} memiliki {$highMax} mata kuliah pada hari {$dayName} WITA (disarankan maksimal {$idealPerDay} MK/hari).",
                    ));
                }
            }
        }

        return $findings;
    }

    /**
     * Dosen pimpinan tidak boleh dijadwalkan hari Kamis selama masa jabatannya (B11).
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function leadershipThursday(ScheduleVersion $version): Collection
    {
        if ($version->period->start_date === null || $version->period->end_date === null) {
            return collect();
        }

        $from = CarbonImmutable::parse($version->effective_from->toDateString());
        $to = CarbonImmutable::parse(($version->effective_to ?? $version->period->end_date)->toDateString());

        return $version->sessions
            ->filter(fn (ScheduleSession $session): bool => $session->mode !== SessionMode::Unscheduled && $session->day_of_week === 4)
            ->flatMap(function (ScheduleSession $session) use ($version, $from, $to): Collection {
                [$phaseFrom, $phaseTo] = $this->phaseWindow($version->period, $session->phase, $from, $to);

                if ($phaseFrom->greaterThan($phaseTo)) {
                    return collect();
                }

                return $session->lecturers
                    ->filter(fn (Lecturer $lecturer): bool => $this->isLeaderDuring($lecturer, $phaseFrom, $phaseTo))
                    ->map(fn (Lecturer $lecturer): array => $this->finding(
                        'LEADERSHIP_THURSDAY',
                        IssueSeverity::Error,
                        [$session->id],
                        "{$lecturer->name} (pimpinan) dijadwalkan pada hari Kamis: {$this->label($session)}.",
                    ));
            });
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function phaseWindow(Period $period, SessionPhase $phase, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return match ($phase) {
            SessionPhase::BeforeUts => [
                $from,
                $period->uts_start !== null ? $to->min(CarbonImmutable::parse($period->uts_start->toDateString())->subDay()) : $to,
            ],
            SessionPhase::AfterUts => [
                $period->uts_end !== null ? $from->max(CarbonImmutable::parse($period->uts_end->toDateString())->addDay()) : $from,
                $to,
            ],
            SessionPhase::Full => [$from, $to],
        };
    }

    /**
     * Kapasitas ruang lebih kecil dari jumlah peserta. Hanya peringatan selama kebijakan belum ditetapkan.
     *
     * @param  Collection<int, ScheduleSession>  $sessions
     * @return Collection<int, array<string, mixed>>
     */
    private function capacity(Collection $sessions): Collection
    {
        $severity = config('sicma.scheduler.capacity_blocks_publish') ? IssueSeverity::Error : IssueSeverity::Warning;
        $repeatCourseCounts = [];

        foreach ($sessions as $session) {
            $normalizedTitle = Str::lower(Str::squish($session->title));
            foreach ($session->participants as $participant) {
                if ($participant->isRepeat()) {
                    $repeatCourseCounts[$participant->id][$normalizedTitle] = ($repeatCourseCounts[$participant->id][$normalizedTitle] ?? 0) + 1;
                }
            }
        }

        return $sessions
            ->filter(fn (ScheduleSession $session): bool => $session->blocksRoom())
            ->flatMap(function (ScheduleSession $session) use ($severity, $repeatCourseCounts): array {
                if ($session->room === null || $session->room->capacity === null || $session->participants->contains(fn (ClassGroup $participant): bool => $participant->student_count === null)) {
                    return [];
                }

                $normalizedTitle = Str::lower(Str::squish($session->title));
                $students = $session->participants->sum(function (ClassGroup $participant) use ($repeatCourseCounts, $normalizedTitle): int {
                    $count = (int) $participant->student_count;
                    if ($participant->isRepeat()) {
                        $k = $repeatCourseCounts[$participant->id][$normalizedTitle] ?? 1;
                        if ($k > 1) {
                            return (int) ceil($count / $k);
                        }
                    }

                    return $count;
                });

                return $students > $session->room->capacity
                    ? [$this->finding('CAPACITY_EXCEEDED', $severity, [$session->id], "{$session->room->name} ({$session->room->capacity} kursi) kurang untuk {$students} mahasiswa: {$this->label($session)}.")]
                    : [];
            });
    }

    /**
     * @param  Collection<int, ScheduleSession>  $sessions
     * @return Collection<int, array<string, mixed>>
     */
    private function unverifiedLecturers(Collection $sessions): Collection
    {
        return $sessions
            ->flatMap(fn (ScheduleSession $session): Collection => $session->lecturers
                ->where('profile_status', LecturerProfileStatus::Unverified)
                ->map(fn (Lecturer $lecturer): array => ['lecturer' => $lecturer, 'session' => $session]))
            ->groupBy(fn (array $row): int => $row['lecturer']->id)
            ->map(fn (Collection $rows): array => $this->finding(
                'UNVERIFIED_LECTURER',
                IssueSeverity::Warning,
                $rows->pluck('session.id')->unique()->values()->all(),
                $rows->first()['lecturer']->name.' masih "Perlu verifikasi" ('.$rows->count().' sesi).',
            ))
            ->values();
    }

    /**
     * Beban SKS dosen melebihi batas maksimum yang sudah ditetapkan (NULL = belum ditetapkan, tidak diperiksa).
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function lecturerLoad(ScheduleVersion $version): Collection
    {
        $lecturers = $version->sessions->flatMap->lecturers->unique('id');

        $jointCourseIds = $version->sessions
            ->filter(fn (ScheduleSession $session): bool => $session->courseOffering?->course_id !== null && $session->participants->count() > 1)
            ->map(fn (ScheduleSession $session): int => (int) $session->courseOffering->course_id)
            ->unique()
            ->values();

        $offeringsByCourseAndClass = $jointCourseIds->isEmpty()
            ? collect()
            : CourseOffering::query()
                ->where('period_id', $version->period_id)
                ->whereIn('course_id', $jointCourseIds)
                ->with('course')
                ->get()
                ->keyBy(fn (CourseOffering $offering): string => "{$offering->course_id}|{$offering->class_group_id}");

        return $lecturers->flatMap(function (Lecturer $lecturer) use ($version, $offeringsByCourseAndClass): array {
            $max = $lecturer->loadTargets->firstWhere('period_id', $version->period_id)?->max_sks;

            if ($max === null) {
                return [];
            }

            $sessions = $version->sessions->filter(fn (ScheduleSession $session): bool => $session->lecturers->contains('id', $lecturer->id));
            $load = 0.0;
            $pending = 0;

            /** @var array<int, CourseOffering> $countedOfferings */
            $countedOfferings = [];

            foreach ($sessions as $session) {
                if ($session->course_offering_id === null || $session->courseOffering === null) {
                    $pending++;

                    continue;
                }

                $countedOfferings[$session->courseOffering->id] = $session->courseOffering;

                if ($session->participants->count() > 1 && $session->courseOffering->course_id !== null) {
                    foreach ($session->participants as $participant) {
                        $participantOffering = $offeringsByCourseAndClass->get("{$session->courseOffering->course_id}|{$participant->id}");
                        if ($participantOffering !== null) {
                            $countedOfferings[$participantOffering->id] = $participantOffering;
                        }
                    }
                }
            }

            foreach ($countedOfferings as $offering) {
                $credit = $this->teachingLoads->semesterSks($offering);
                if ($credit === null) {
                    $pending++;
                } else {
                    $load += $credit;
                }
            }

            $issues = [];
            if ($load > (float) $max) {
                $issues[] = $this->finding('LOAD_EXCEEDED', IssueSeverity::Error, $sessions->pluck('id')->values()->all(), "{$lecturer->name} mendapat {$load} SKS, melebihi batas maksimum {$max} SKS.");
            }
            if ($pending > 0) {
                $issues[] = $this->finding('LOAD_UNCONFIRMED', IssueSeverity::Error, $sessions->pluck('id')->values()->all(), "Beban {$lecturer->name} belum lengkap. Hubungkan {$pending} penawaran ke mata kuliah sebelum memeriksa maksimum {$max} SKS.");
            }

            return $issues;
        });
    }

    /**
     * Kemunculan sesi draf yang beririsan dengan reservasi aktif sejak tanggal berlaku (B10).
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function reservationConflicts(ScheduleVersion $version): Collection
    {
        $effectiveFrom = $version->effective_from
            ? CarbonImmutable::parse($version->effective_from->toDateString())->max(now()->startOfDay())
            : now()->startOfDay();

        $reservationBlocks = RoomBlock::query()
            ->active()
            ->whereIn('source_type', [RoomBlockSource::Reservation, RoomBlockSource::Closure])
            ->where('end_at', '>', $effectiveFrom)
            ->get()
            ->groupBy('room_id');

        if ($reservationBlocks->isEmpty()) {
            return collect();
        }

        $sessions = $version->sessions->keyBy('id');

        return collect($this->blocks->occurrences($version))
            // Pertemuan yang sudah dipindah Keti tidak menempati ruang aslinya.
            ->filter(fn (array $occurrence): bool => $occurrence['is_active'])
            ->flatMap(function (array $occurrence) use ($reservationBlocks, $sessions): array {
                $start = CarbonImmutable::parse($occurrence['start_at']);
                $end = CarbonImmutable::parse($occurrence['end_at']);

                return $reservationBlocks->get($occurrence['room_id'], collect())
                    ->filter(fn (RoomBlock $block): bool => $block->start_at->lessThan($end) && $block->end_at->greaterThan($start))
                    ->map(function (RoomBlock $block) use ($occurrence, $sessions): array {
                        $session = $sessions[$occurrence['source_id']];
                        $roomName = $session->room?->name ?? "Ruang #{$occurrence['room_id']}";

                        return $this->finding(
                            $block->source_type === RoomBlockSource::Closure ? 'ROOM_CLOSED' : 'RESERVATION_CONFLICT',
                            IssueSeverity::Error,
                            [$occurrence['source_id']],
                            $this->label($session).' bentrok dengan '.($block->source_type === RoomBlockSource::Closure ? 'penutupan ruang' : 'reservasi').' di '.$roomName.' pada '.Wita::date($block->start_at).' '.Wita::range($block->start_at, $block->end_at).'.',
                        );
                    })
                    ->all();
            })
            ->values();
    }

    /**
     * Peringatkan bila satu sesi memiliki lebih dari 2 dosen (1 pengampu + 1 mitra).
     *
     * @param  Collection<int, ScheduleSession>  $sessions
     * @return Collection<int, array<string, mixed>>
     */
    private function teamSize(Collection $sessions): Collection
    {
        return $sessions
            ->filter(fn (ScheduleSession $session): bool => $session->lecturers->count() > 2)
            ->map(function (ScheduleSession $session): array {
                $count = $session->lecturers->count();

                return $this->finding(
                    'TEAM_EXCEEDS_LIMIT',
                    IssueSeverity::Warning,
                    [$session->id],
                    "{$this->label($session)} memiliki {$count} dosen (maksimal 1 pengampu dan 1 mitra). Rapikan di Pembagian SKS atau jalankan Bagi Beban Otomatis.",
                );
            })
            ->values();
    }

    /**
     * Sarankan penggabungan sesi yang diduga merupakan kuliah bersama (beda ruang/mode atau kelas mengulang).
     *
     * @param  Collection<int, ScheduleSession>  $sessions
     * @return Collection<int, array<string, mixed>>
     */
    private function jointSuggestions(Collection $sessions): Collection
    {
        $findings = collect();

        $leadIds = fn (ScheduleSession $session): Collection => $session->lecturers
            ->filter(fn (Lecturer $lecturer): bool => ($lecturer->pivot->role ?? '') === 'lead')
            ->pluck('id');

        $normalizeTitle = fn (string $title): string => Str::lower(Str::squish($title));

        $timed = $sessions->filter(fn (ScheduleSession $session): bool => $session->mode !== SessionMode::Unscheduled
            && $session->day_of_week !== null
            && $session->start_minute !== null
            && $session->end_minute !== null)->values();

        foreach ($timed->groupBy('day_of_week') as $daySessions) {
            $ordered = $daySessions->sortBy('start_minute')->values();
            foreach ($ordered as $i => $a) {
                $aTitle = $normalizeTitle($a->title);
                $aLeads = $leadIds($a);
                if ($aLeads->isEmpty()) {
                    continue;
                }

                foreach ($ordered->slice($i + 1) as $b) {
                    if ($b->start_minute !== $a->start_minute) {
                        break;
                    }

                    if (! $this->phasesOverlap($a->phase, $b->phase)) {
                        continue;
                    }

                    if ($normalizeTitle($b->title) !== $aTitle) {
                        continue;
                    }

                    if ($a->mode === $b->mode && $a->room_id === $b->room_id) {
                        continue;
                    }

                    if ($aLeads->intersect($leadIds($b))->isEmpty()) {
                        continue;
                    }

                    $aRepeatOnly = $a->participants->isNotEmpty() && $a->participants->every(fn (ClassGroup $group): bool => $group->isRepeat());
                    $bHasRegular = $b->participants->contains(fn (ClassGroup $group): bool => ! $group->isRepeat());
                    $bRepeatOnly = $b->participants->isNotEmpty() && $b->participants->every(fn (ClassGroup $group): bool => $group->isRepeat());
                    $aHasRegular = $a->participants->contains(fn (ClassGroup $group): bool => ! $group->isRepeat());

                    [$source, $target] = ($bRepeatOnly && $aHasRegular && ! $aRepeatOnly)
                        ? [$b, $a]
                        : [$a, $b];

                    $findings->push($this->finding(
                        'JOINT_CANDIDATE',
                        IssueSeverity::Warning,
                        [$source->id, $target->id],
                        "{$this->label($source)} dan {$this->label($target)} memiliki hari, jam mulai, mata kuliah, dan dosen pengampu yang sama tetapi berbeda ruang/mode — periksa apakah perlu digabung.",
                    ));
                }
            }
        }

        $regularTimed = $timed->filter(fn (ScheduleSession $session): bool => $session->participants
            ->contains(fn (ClassGroup $group): bool => ! $group->isRepeat()))->values();

        foreach ($sessions as $repeatSession) {
            if ($repeatSession->participants->isEmpty() || ! $repeatSession->participants->every(fn (ClassGroup $group): bool => $group->isRepeat())) {
                continue;
            }

            $isUnscheduled = $repeatSession->mode === SessionMode::Unscheduled
                || $repeatSession->day_of_week === null
                || $repeatSession->start_minute === null;

            if (! $isUnscheduled && $repeatSession->end_minute === null) {
                continue;
            }

            $repeatTitle = $normalizeTitle($repeatSession->title);
            $repeatLeads = $leadIds($repeatSession);

            $regularSession = $regularTimed->first(function (ScheduleSession $candidate) use ($repeatSession, $repeatTitle, $repeatLeads, $normalizeTitle, $leadIds): bool {
                if ($candidate->id === $repeatSession->id) {
                    return false;
                }

                if ($normalizeTitle($candidate->title) !== $repeatTitle) {
                    return false;
                }

                if ($repeatLeads->isNotEmpty() && $repeatLeads->intersect($leadIds($candidate))->isEmpty()) {
                    return false;
                }

                return true;
            });

            if ($regularSession !== null) {
                $findings->push($this->finding(
                    'REPEAT_MERGE_SUGGESTION',
                    IssueSeverity::Warning,
                    [$repeatSession->id, $regularSession->id],
                    "{$this->label($repeatSession)} dapat digabung dengan sesi reguler {$this->label($regularSession)}.",
                ));
            }
        }

        return $findings;
    }

    private function isLeaderDuring(Lecturer $lecturer, CarbonImmutable $from, CarbonImmutable $to): bool
    {
        return $lecturer->leadershipTerms->contains(fn ($term): bool => $term->valid_from->toDateString() <= $to->toDateString()
            && ($term->valid_to === null || $term->valid_to->toDateString() >= $from->toDateString()));
    }

    /** @return Collection<int, array<string, mixed>> */
    private function availability(ScheduleVersion $version): Collection
    {
        $availability = LecturerAvailability::query()->where('period_id', $version->period_id)->get()
            ->map(fn (LecturerAvailability $entry): array => ['lecturer' => $entry->lecturer_id, 'day' => $entry->day_of_week,
                'start' => $entry->start_minute, 'end' => $entry->end_minute, 'type' => $entry->type->value])->all();

        return $version->sessions->filter(fn (ScheduleSession $session): bool => $session->mode !== SessionMode::Unscheduled
            && $session->day_of_week !== null && $session->start_minute !== null && $session->end_minute !== null)
            ->filter(fn (ScheduleSession $session): bool => ! $this->solver->available(['lecturers' => $session->lecturers->pluck('id')->all()],
                $session->day_of_week, $session->start_minute, $session->end_minute, ['availability' => $availability]))
            ->map(fn (ScheduleSession $session): array => $this->finding('LECTURER_UNAVAILABLE', IssueSeverity::Error, [$session->id],
                $this->label($session).' berada di luar ketersediaan pengajar.'))->values();
    }

    private function phasesOverlap(SessionPhase $a, SessionPhase $b): bool
    {
        return $a === SessionPhase::Full || $b === SessionPhase::Full || $a === $b;
    }

    private function label(ScheduleSession $session): string
    {
        $classes = $session->participants->pluck('name')->implode(' + ');

        return $session->title.($classes !== '' ? ' '.$classes : '');
    }

    private function clock(int $minutes): string
    {
        return sprintf('%02d.%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /**
     * @param  list<int>  $sessionIds
     * @return array{code: string, severity: IssueSeverity, session_ids: list<int>, message: string}
     */
    private function finding(string $code, IssueSeverity $severity, array $sessionIds, string $message): array
    {
        return ['code' => $code, 'severity' => $severity, 'session_ids' => $sessionIds, 'message' => $message];
    }
}
