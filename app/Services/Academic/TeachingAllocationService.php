<?php

namespace App\Services\Academic;

use App\Enums\LecturerProfileStatus;
use App\Enums\ScheduleSource;
use App\Enums\SessionPhase;
use App\Enums\TeachingRole;
use App\Models\Academic\CourseOffering;
use App\Models\Academic\Period;
use App\Models\Lecturer\Lecturer;
use App\Models\Lecturer\LecturerExpertise;
use App\Models\Lecturer\LecturerLoadTarget;
use App\Models\Lecturer\TeachingAssignment;
use App\Models\Scheduling\ScheduleVersion;
use App\Services\Account\AuditLogger;
use App\Services\Scheduling\ScheduleDraftService;
use App\Services\Scheduling\SchedulerService;
use App\Services\Scheduling\ScheduleValidator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TeachingAllocationService
{
    public function __construct(
        private LecturerService $lecturerService,
        private TeachingLoadService $loads,
        private AuditLogger $audit,
        private SchedulerService $scheduler,
        private ScheduleDraftService $drafts,
        private ScheduleValidator $validator,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function preview(Period $period, bool $lock = false): array
    {
        $offerings = CourseOffering::query()->whereBelongsTo($period)->with(['course', 'classGroup'])
            ->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get()->keyBy('id');
        $assignments = TeachingAssignment::query()->whereIn('course_offering_id', $offerings->modelKeys())
            ->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get();
        $lecturers = Lecturer::query()->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get()->keyBy('id');
        $targets = LecturerLoadTarget::query()->whereBelongsTo($period)->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())->get()->keyBy('lecturer_id');
        $excludedSet = LecturerExpertise::query()
            ->where('field', LecturerExpertise::ADMIN_EXCLUDED)
            ->whereIn('course_id', $offerings->pluck('course_id')->unique())
            ->get(['lecturer_id', 'course_id'])
            ->mapWithKeys(fn (LecturerExpertise $item): array => [$item->course_id.':'.$item->lecturer_id => true])
            ->all();
        $eligible = $this->lecturerService->instructorIdsByOffering($offerings->values(), $lecturers->values(), $lock);
        $current = array_fill_keys($lecturers->modelKeys(), 0);
        $policy = [];
        foreach ($lecturers as $lecturer) {
            $target = $targets->get($lecturer->id);
            $policy[$lecturer->id] = [
                'target' => $target?->target_sks === null ? null : (int) round((float) $target->target_sks * 100),
                'max' => $target?->max_sks === null ? null : (int) round((float) $target->max_sks * 100),
                'receive' => $lecturer->is_active && $lecturer->profile_status === LecturerProfileStatus::Verified
                    && $target?->target_sks !== null && $target?->max_sks !== null
                    && (float) $target->target_sks >= 0
                    && (float) $target->max_sks >= (float) $target->target_sks,
            ];
        }

        $units = [];
        $owners = [];
        $warnings = [];
        foreach ($assignments->groupBy(fn (TeachingAssignment $assignment): string => $assignment->course_offering_id.':'.$assignment->lecturer_id) as $team) {
            $first = $team->first();
            $offering = $offerings[$first->course_offering_id];
            $sks = $this->loads->semesterSks($offering);
            if ($sks === null || $sks <= 0 || ! isset($policy[$first->lecturer_id])) {
                $warnings[] = 'Periksa mata kuliah atau profil dosen pada penawaran #'.$offering->id.'.';

                continue;
            }
            $current[$first->lecturer_id] += $sks * 100;
            $owners[$offering->id][$first->lecturer_id] = true;
            $units[] = [
                'offering_id' => $offering->id, 'from' => $first->lecturer_id, 'to' => $first->lecturer_id,
                'assignment_ids' => $team->modelKeys(), 'sks' => $sks * 100,
                'locked' => $team->contains('is_locked', true),
                'role' => $team->pluck('role')->map(fn ($role) => $role->label())->unique()->implode(' + '),
            ];
        }

        $before = $current;

        $assignmentsByOffering = $assignments->groupBy('course_offering_id');
        $assigns = [];
        $leadlessOfferings = $offerings
            ->filter(function (CourseOffering $offering) use ($assignmentsByOffering): bool {
                $sksValue = $this->loads->semesterSks($offering);
                if ($sksValue === null || $sksValue <= 0) {
                    return false;
                }

                $rows = $assignmentsByOffering->get($offering->id, collect());

                return ! $rows->contains('role', TeachingRole::Lead);
            })
            ->values();

        // Fase 0: Penugasan awal otomatis untuk kelas yang belum memiliki pengampu.
        if ($leadlessOfferings->isNotEmpty()) {
            $receivableCandidateCount = fn (CourseOffering $offering): int => count(array_filter(
                $eligible[$offering->id] ?? [],
                fn (int $lecturerId): bool => $policy[$lecturerId]['receive'] ?? false,
            ));

            $orderedOfferings = $leadlessOfferings
                ->sortBy(fn (CourseOffering $offering): array => [$receivableCandidateCount($offering), $offering->id])
                ->values();

            $initiallyEmptyIds = $orderedOfferings
                ->filter(fn (CourseOffering $offering): bool => $assignmentsByOffering->get($offering->id, collect())->isEmpty())
                ->pluck('id')
                ->flip()
                ->all();

            $unfilledLeadCount = 0;

            foreach ($orderedOfferings as $offering) {
                $sksValue = (float) $this->loads->semesterSks($offering);
                $sksCents = (int) round($sksValue * 100);
                $bestId = $this->pickAutoAssignCandidate(
                    $eligible[$offering->id] ?? [],
                    $owners[$offering->id] ?? [],
                    $policy,
                    $current,
                    $sksCents,
                );

                if ($bestId === null) {
                    $unfilledLeadCount++;

                    continue;
                }

                $current[$bestId] += $sksCents;
                $owners[$offering->id][$bestId] = true;
                $assigns[] = [
                    'offering_id' => $offering->id,
                    'label' => ($offering->course?->name ?? 'Mata kuliah #'.$offering->course_id).' · '.$offering->classGroup?->name,
                    'lecturer_id' => $bestId,
                    'lecturer_name' => $lecturers[$bestId]->name,
                    'role' => TeachingRole::Lead->label(),
                    'role_value' => TeachingRole::Lead->value,
                    'sks' => $sksValue,
                ];
            }

            foreach ($orderedOfferings as $offering) {
                if (! isset($initiallyEmptyIds[$offering->id]) || count($owners[$offering->id] ?? []) !== 1) {
                    continue;
                }

                $sksValue = (float) $this->loads->semesterSks($offering);
                $sksCents = (int) round($sksValue * 100);
                $bestId = $this->pickAutoAssignCandidate(
                    $eligible[$offering->id] ?? [],
                    $owners[$offering->id] ?? [],
                    $policy,
                    $current,
                    $sksCents,
                );

                if ($bestId === null) {
                    continue;
                }

                $current[$bestId] += $sksCents;
                $owners[$offering->id][$bestId] = true;
                $assigns[] = [
                    'offering_id' => $offering->id,
                    'label' => ($offering->course?->name ?? 'Mata kuliah #'.$offering->course_id).' · '.$offering->classGroup?->name,
                    'lecturer_id' => $bestId,
                    'lecturer_name' => $lecturers[$bestId]->name,
                    'role' => TeachingRole::Partner->label(),
                    'role_value' => TeachingRole::Partner->value,
                    'sks' => $sksValue,
                ];
            }

            if ($unfilledLeadCount > 0) {
                $warnings[] = "{$unfilledLeadCount} kelas belum memiliki dosen pengampu karena belum tersedia dosen layak dengan sisa kapasitas SKS. Periksa daftar mata kuliah serta target dan maksimum SKS dosen di Data Dosen.";
            }
        }

        // Fase 1: Rampingkan kelas dengan lebih dari 2 dosen (pengampu/mitra berlebih) menjadi maksimal 1 pengampu + 1 mitra.
        $trims = [];

        foreach ($assignmentsByOffering as $offeringId => $offeringRows) {
            $offering = $offerings->get($offeringId);
            if ($offering === null) {
                continue;
            }

            if ($offeringRows->pluck('lecturer_id')->unique()->count() <= 2) {
                continue;
            }

            $label = ($offering->course?->name ?? 'Mata kuliah #'.$offering->course_id).' · '.$offering->classGroup?->name;
            $sksValue = $this->loads->semesterSks($offering);
            $sksCents = ($sksValue !== null && $sksValue > 0) ? $sksValue * 100 : 0;
            $removedIds = [];

            // Langkah 1a: Rampingkan pengampu berlebih jika total dosen unik pada penawaran > 2.
            $leads = $this->trimCandidatesByLecturer($offeringRows->where('role', TeachingRole::Lead));
            $distinctCount = fn (): int => $offeringRows
                ->reject(fn (TeachingAssignment $assignment): bool => isset($removedIds[$assignment->id]))
                ->pluck('lecturer_id')
                ->unique()
                ->count();

            while (count($leads) > 1 && $distinctCount() > 2) {
                $picked = $this->pickTrimCandidate($leads, $offering->course_id, $policy, $current, $excludedSet, $sksCents);
                if ($picked === null) {
                    $warnings[] = "{$label} memiliki lebih dari satu pengampu namun semuanya terkunci. Buka kunci salah satu pengampu agar tim dapat dirampingkan menjadi maksimal 2 dosen.";

                    break;
                }

                $bestId = $picked['lecturer_id'];
                $chosen = $leads[$bestId];
                unset($leads[$bestId]);

                $this->applyTrimCandidate(
                    $chosen,
                    $offering,
                    $offeringRows,
                    $removedIds,
                    $current,
                    $owners,
                    $units,
                    $trims,
                    $lecturers,
                    $label,
                    $sksCents,
                    TeachingRole::Lead,
                    $picked['reason'],
                );
            }

            // Langkah 1b: Rampingkan mitra berlebih (di luar dosen yang masih menjadi pengampu).
            $remainingLeadIds = array_keys($leads);
            $partnerRows = $offeringRows->filter(
                fn (TeachingAssignment $assignment): bool => $assignment->role === TeachingRole::Partner
                    && ! isset($removedIds[$assignment->id])
                    && ! in_array($assignment->lecturer_id, $remainingLeadIds, true),
            );
            $partners = $this->trimCandidatesByLecturer($partnerRows);

            while (count($partners) > 1) {
                $picked = $this->pickTrimCandidate($partners, $offering->course_id, $policy, $current, $excludedSet, $sksCents);
                if ($picked === null) {
                    $warnings[] = "{$label} memiliki lebih dari satu mitra namun semuanya terkunci. Buka kunci salah satu mitra agar tim dapat dirampingkan menjadi maksimal 2 dosen.";

                    break;
                }

                $bestId = $picked['lecturer_id'];
                $chosen = $partners[$bestId];
                unset($partners[$bestId]);

                $this->applyTrimCandidate(
                    $chosen,
                    $offering,
                    $offeringRows,
                    $removedIds,
                    $current,
                    $owners,
                    $units,
                    $trims,
                    $lecturers,
                    $label,
                    $sksCents,
                    TeachingRole::Partner,
                    $picked['reason'],
                );
            }
        }

        // Fase 2: Pemerataan SKS antar dosen yang memenuhi syarat pada sisa penugasan.
        for ($pass = 0; $pass < count($units); $pass++) {
            $best = null;
            foreach ($units as $index => $unit) {
                $from = $unit['to'];
                if ($unit['locked']
                    || (($policy[$from]['target'] === null || $current[$from] <= $policy[$from]['target'])
                        && ($policy[$from]['max'] === null || $current[$from] <= $policy[$from]['max']))) {
                    continue;
                }
                foreach ($eligible[$unit['offering_id']] as $to) {
                    if (! ($policy[$to]['receive'] ?? false) || isset($owners[$unit['offering_id']][$to])
                        || $policy[$to]['max'] < $current[$to] + $unit['sks']) {
                        continue;
                    }
                    $fromTarget = $policy[$from]['target'];
                    $fromMax = $policy[$from]['max'];
                    $fromAfter = $current[$from] - $unit['sks'];
                    $toAfter = $current[$to] + $unit['sks'];
                    $overloadGain = $fromMax === null ? 0 : max(0, $current[$from] - $fromMax) - max(0, $fromAfter - $fromMax);
                    $targetGain = $fromTarget === null ? 0 : ($current[$from] - $fromTarget) ** 2 - ($fromAfter - $fromTarget) ** 2;
                    $targetGain += ($current[$to] - $policy[$to]['target']) ** 2 - ($toAfter - $policy[$to]['target']) ** 2;
                    if ($overloadGain < 0 || ($overloadGain === 0 && $targetGain <= 0)) {
                        continue;
                    }
                    if ($best === null || $overloadGain > $best['overload_gain']
                        || ($overloadGain === $best['overload_gain'] && $targetGain > $best['target_gain'])) {
                        $best = ['unit' => $index, 'from' => $from, 'to' => $to, 'overload_gain' => $overloadGain, 'target_gain' => $targetGain];
                    }
                }
            }
            if ($best === null) {
                break;
            }
            $unit = $units[$best['unit']];
            $current[$best['from']] -= $unit['sks'];
            $current[$best['to']] += $unit['sks'];
            unset($owners[$unit['offering_id']][$best['from']]);
            $owners[$unit['offering_id']][$best['to']] = true;
            $units[$best['unit']]['to'] = $best['to'];
        }

        $moves = [];
        foreach ($units as $unit) {
            if ($unit['from'] === $unit['to']) {
                continue;
            }
            $offering = $offerings[$unit['offering_id']];
            $moves[] = [...$unit,
                'label' => $offering->course->name.' · '.$offering->classGroup?->name,
                'from_name' => $lecturers[$unit['from']]->name, 'to_name' => $lecturers[$unit['to']]->name,
                'sks' => $unit['sks'] / 100,
            ];
        }
        $summary = [];
        foreach ($lecturers as $lecturer) {
            $id = $lecturer->id;
            $row = $policy[$id];
            if ($before[$id] === 0 && $current[$id] === 0) {
                continue;
            }
            $summary[] = ['name' => $lecturer->name, 'before' => $before[$id] / 100, 'after' => $current[$id] / 100,
                'target' => $row['target'] === null ? null : $row['target'] / 100,
                'max' => $row['max'] === null ? null : $row['max'] / 100,
            ];
            if ($row['max'] !== null && $current[$id] > $row['max']) {
                $warnings[] = $lecturer->name.' masih melebihi maksimum. Periksa penugasan terkunci serta dosen lain yang layak dan memiliki sisa kapasitas.';
            }
        }
        $missingPolicy = collect($eligible)->flatten()->unique()
            ->filter(fn (int $id): bool => isset($policy[$id]) && ! $policy[$id]['receive'])->count();
        if ($missingPolicy > 0) {
            $warnings[] = "{$missingPolicy} dosen belum memenuhi syarat sebagai penerima. Periksa status aktif, verifikasi, target, dan maksimum SKS.";
        }

        $base = $this->scheduler->baseVersion($period);
        if ($base !== null && $lock) {
            $base = ScheduleVersion::query()->whereKey($base->id)->lockForUpdate()->firstOrFail();
        }
        $sessions = $base?->sessions()->with('lecturers')->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())->get() ?? collect();
        $affectedOfferings = array_values(array_unique([
            ...array_column($assigns, 'offering_id'),
            ...array_column($trims, 'offering_id'),
            ...array_column($moves, 'offering_id'),
        ]));
        $affected = $sessions->whereIn('course_offering_id', $affectedOfferings)->count();
        $fingerprint = hash('sha256', json_encode([
            $period->only(['id', 'start_date', 'end_date']),
            $offerings->map(fn ($offering) => [$offering->id, $offering->course_id, $offering->class_group_id, $offering->course?->sks]),
            $assignments->map->only(['id', 'course_offering_id', 'lecturer_id', 'role', 'phase', 'is_locked']),
            $lecturers->map->only(['id', 'name', 'is_active', 'profile_status']), $policy, $eligible,
            $base?->only(['id', 'status', 'lock_version']),
            $sessions->map(fn ($session) => [$session->getAttributes(), $session->lecturers->map(fn ($lecturer) => [$lecturer->id, $lecturer->pivot->role])]),
            $assigns,
            $trims,
            $moves,
        ], JSON_THROW_ON_ERROR));

        return [
            'fingerprint' => $fingerprint,
            'assigns' => $assigns,
            'empty_offerings_count' => $leadlessOfferings->count(),
            'trims' => $trims,
            'moves' => $moves,
            'loads' => $summary,
            'warnings' => $warnings,
            'base_id' => $base?->id,
            'base_version_no' => $base?->version_no,
            'affected_sessions' => $affected,
        ];
    }

    /**
     * @return array{count: int, trimmed: int, assigned: int, draft_id: int|null}
     */
    public function apply(string $fingerprint): array
    {
        return DB::transaction(function () use ($fingerprint): array {
            $period = Period::query()->active()->lockForUpdate()->firstOrFail();
            $plan = $this->preview($period, lock: true);
            if (($plan['assigns'] === [] && $plan['moves'] === [] && $plan['trims'] === []) || ! hash_equals($plan['fingerprint'], $fingerprint)) {
                throw ValidationException::withMessages(['fingerprint' => 'Data pembagian berubah. Hitung ulang dan tinjau usulan terbaru.']);
            }

            foreach ($plan['assigns'] as $assign) {
                $created = TeachingAssignment::create([
                    'course_offering_id' => $assign['offering_id'],
                    'lecturer_id' => $assign['lecturer_id'],
                    'role' => TeachingRole::from($assign['role_value']),
                    'phase' => SessionPhase::Full,
                    'is_locked' => false,
                ]);
                $this->audit->log(
                    'teaching_assignment.auto_assigned',
                    $created,
                    null,
                    [
                        'course_offering_id' => $created->course_offering_id,
                        'lecturer_id' => $created->lecturer_id,
                        'role' => $created->role->value,
                        'phase' => $created->phase->value,
                    ],
                );
            }

            $trimIds = collect($plan['trims'])->pluck('assignment_ids')->flatten()->all();
            if ($trimIds !== []) {
                $trimmedAssignments = TeachingAssignment::query()->whereKey($trimIds)->get();
                foreach ($trimmedAssignments as $trimmed) {
                    $this->audit->log(
                        'teaching_assignment.trimmed',
                        $trimmed,
                        $trimmed->only(['course_offering_id', 'lecturer_id', 'role', 'phase']),
                        null,
                    );
                    $trimmed->delete();
                }
            }

            $assignments = TeachingAssignment::query()->whereKey(collect($plan['moves'])->pluck('assignment_ids')->flatten()->all())->get()->keyBy('id');
            foreach ($plan['moves'] as $move) {
                foreach ($move['assignment_ids'] as $id) {
                    $assignment = $assignments[$id];
                    $assignment->update(['lecturer_id' => $move['to']]);
                    $this->audit->log('teaching_assignment.reallocated', $assignment, ['lecturer_id' => $move['from']], ['lecturer_id' => $move['to']]);
                }
            }

            $draft = null;
            if ($plan['affected_sessions'] > 0) {
                $affectedOfferings = array_values(array_unique([
                    ...array_column($plan['assigns'], 'offering_id'),
                    ...array_column($plan['trims'], 'offering_id'),
                    ...array_column($plan['moves'], 'offering_id'),
                ]));
                $base = ScheduleVersion::query()->findOrFail($plan['base_id']);
                $draft = $this->drafts->create($period, ScheduleSource::Manual, $base);
                $offerings = CourseOffering::query()->whereKey($affectedOfferings)->with('teachingAssignments')->get()->keyBy('id');
                foreach ($draft->sessions()->whereIn('course_offering_id', $offerings->modelKeys())->get() as $session) {
                    $team = $offerings[$session->course_offering_id]->teachingAssignments
                        ->filter(fn (TeachingAssignment $assignment): bool => $session->phase === SessionPhase::Full
                            || $assignment->phase === SessionPhase::Full || $session->phase === $assignment->phase);
                    $session->lecturers()->sync($team->mapWithKeys(fn (TeachingAssignment $assignment): array => [
                        $assignment->lecturer_id => ['role' => $assignment->role->value],
                    ])->all());
                }
                $this->validator->validate($draft);
            }
            $this->audit->log('teaching.balance_applied', $period, null, [
                'assigned' => count($plan['assigns']),
                'count' => count($plan['moves']),
                'trimmed' => count($plan['trims']),
                'draft_id' => $draft?->id,
            ]);

            return [
                'count' => count($plan['moves']),
                'trimmed' => count($plan['trims']),
                'assigned' => count($plan['assigns']),
                'draft_id' => $draft?->id,
            ];
        }, attempts: 3);
    }

    /**
     * Pilih dosen layak yang masih punya sisa kapasitas SKS dan paling membutuhkan tambahan beban menuju targetnya.
     *
     * @param  list<int>  $eligibleIds
     * @param  array<int, bool>  $currentOwners
     * @param  array<int, array{target: int|null, max: int|null, receive: bool}>  $policy
     * @param  array<int, int>  $current
     */
    private function pickAutoAssignCandidate(
        array $eligibleIds,
        array $currentOwners,
        array $policy,
        array $current,
        int $sksCents,
    ): ?int {
        $bestId = null;
        $bestScore = null;

        foreach ($eligibleIds as $lecturerId) {
            if (! ($policy[$lecturerId]['receive'] ?? false) || isset($currentOwners[$lecturerId])) {
                continue;
            }

            if ($policy[$lecturerId]['max'] === null || $policy[$lecturerId]['max'] < $current[$lecturerId] + $sksCents) {
                continue;
            }

            $score = [
                $current[$lecturerId] - ($policy[$lecturerId]['target'] ?? 0),
                $current[$lecturerId],
                $lecturerId,
            ];

            if ($bestScore === null || $score < $bestScore) {
                $bestScore = $score;
                $bestId = $lecturerId;
            }
        }

        return $bestId;
    }

    /**
     * Kelompokkan penugasan per dosen untuk kandidat perampingan satu peran.
     *
     * @param  Collection<int, TeachingAssignment>  $rows
     * @return array<int, array{lecturer_id: int, assignment_ids: list<int>, locked: bool, max_assignment_id: int}>
     */
    private function trimCandidatesByLecturer(Collection $rows): array
    {
        $candidates = [];
        foreach ($rows->groupBy('lecturer_id') as $lecturerId => $lecturerRows) {
            $candidates[(int) $lecturerId] = [
                'lecturer_id' => (int) $lecturerId,
                'assignment_ids' => array_values($lecturerRows->modelKeys()),
                'locked' => $lecturerRows->contains('is_locked', true),
                'max_assignment_id' => (int) $lecturerRows->max('id'),
            ];
        }

        return $candidates;
    }

    /**
     * Pilih kandidat dosen tak terkunci dengan skor perampingan tertinggi.
     *
     * @param  array<int, array{lecturer_id: int, assignment_ids: list<int>, locked: bool, max_assignment_id: int}>  $candidates
     * @param  array<int, array{target: int|null, max: int|null, receive: bool}>  $policy
     * @param  array<int, int>  $current
     * @param  array<string, bool>  $excludedSet
     * @return array{lecturer_id: int, reason: string}|null
     */
    private function pickTrimCandidate(
        array $candidates,
        int $courseId,
        array $policy,
        array $current,
        array $excludedSet,
        int $sksCents,
    ): ?array {
        $bestScore = null;
        $bestId = null;
        $bestReason = '';

        foreach ($candidates as $lecturerId => $candidate) {
            if ($candidate['locked'] || ! isset($policy[$lecturerId])) {
                continue;
            }

            $max = $policy[$lecturerId]['max'];
            $target = $policy[$lecturerId]['target'];
            $loadBefore = $current[$lecturerId];
            $loadAfter = max(0, $loadBefore - $sksCents);

            $overloadGain = $max === null ? 0 : max(0, $loadBefore - $max) - max(0, $loadAfter - $max);
            $targetGain = $target === null ? 0 : ($loadBefore - $target) ** 2 - ($loadAfter - $target) ** 2;
            $isExcluded = isset($excludedSet[$courseId.':'.$lecturerId]) ? 1 : 0;

            $score = [$overloadGain, $targetGain, $isExcluded, $loadBefore, $candidate['max_assignment_id']];

            if ($bestScore === null || $score > $bestScore) {
                $bestScore = $score;
                $bestId = $lecturerId;
                $bestReason = match (true) {
                    $overloadGain > 0 => 'Mengurangi beban berlebih di atas maksimum',
                    $targetGain > 0 => 'Menurunkan beban mendekati target SKS',
                    $isExcluded === 1 => 'MK dikecualikan untuk dosen ini di Data Dosen',
                    default => 'Menjaga tim maksimal 1 pengampu dan 1 mitra',
                };
            }
        }

        if ($bestId === null) {
            return null;
        }

        return ['lecturer_id' => $bestId, 'reason' => $bestReason];
    }

    /**
     * Terapkan perampingan kandidat terpilih pada state sementara preview().
     *
     * @param  array{lecturer_id: int, assignment_ids: list<int>, locked: bool, max_assignment_id: int}  $chosen
     * @param  Collection<int, TeachingAssignment>  $offeringRows
     * @param  array<int, bool>  $removedIds
     * @param  array<int, int>  $current
     * @param  array<int, array<int, bool>>  $owners
     * @param  list<array{offering_id: int, from: int, to: int, assignment_ids: list<int>, sks: int, locked: bool, role: string}>  $units
     * @param  list<array{offering_id: int, label: string, lecturer_id: int, lecturer_name: string, assignment_ids: list<int>, sks: float|int, role: string, reason: string}>  $trims
     * @param  Collection<int, Lecturer>  $lecturers
     */
    private function applyTrimCandidate(
        array $chosen,
        CourseOffering $offering,
        Collection $offeringRows,
        array &$removedIds,
        array &$current,
        array &$owners,
        array &$units,
        array &$trims,
        Collection $lecturers,
        string $label,
        int $sksCents,
        TeachingRole $role,
        string $reason,
    ): void {
        $bestId = $chosen['lecturer_id'];
        $trimmedIds = $chosen['assignment_ids'];

        foreach ($trimmedIds as $trimmedId) {
            $removedIds[$trimmedId] = true;
        }

        $remainingForLecturer = $offeringRows->filter(
            fn (TeachingAssignment $assignment): bool => $assignment->lecturer_id === $bestId && ! isset($removedIds[$assignment->id]),
        );

        if ($remainingForLecturer->isEmpty()) {
            $current[$bestId] = max(0, $current[$bestId] - $sksCents);
            unset($owners[$offering->id][$bestId]);
            $units = array_values(array_filter(
                $units,
                fn (array $unit): bool => ! ($unit['offering_id'] === $offering->id && $unit['from'] === $bestId),
            ));
        } else {
            $remainingIds = array_values($remainingForLecturer->modelKeys());
            $remainingLocked = $remainingForLecturer->contains('is_locked', true);
            $remainingRole = $remainingForLecturer->pluck('role')->map(fn ($item): string => $item->label())->unique()->implode(' + ');

            foreach ($units as $unitIndex => $unit) {
                if ($unit['offering_id'] === $offering->id && $unit['from'] === $bestId) {
                    $units[$unitIndex]['assignment_ids'] = $remainingIds;
                    $units[$unitIndex]['locked'] = $remainingLocked;
                    $units[$unitIndex]['role'] = $remainingRole;
                }
            }
        }

        $trims[] = [
            'offering_id' => $offering->id,
            'label' => $label,
            'lecturer_id' => $bestId,
            'lecturer_name' => $lecturers[$bestId]?->name ?? 'Dosen #'.$bestId,
            'assignment_ids' => $trimmedIds,
            'sks' => $sksCents / 100,
            'role' => $role->label(),
            'reason' => $reason,
        ];
    }
}
