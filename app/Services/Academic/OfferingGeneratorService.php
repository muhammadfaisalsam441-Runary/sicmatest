<?php

namespace App\Services\Academic;

use App\Enums\TeachingRole;
use App\Models\Academic\ClassGroup;
use App\Models\Academic\Course;
use App\Models\Academic\CourseOffering;
use App\Models\Academic\Period;
use App\Models\Lecturer\TeachingAssignment;
use App\Services\Account\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Pembangkit penawaran perkuliahan otomatis dari paket kurikulum, penyalinan semester, dan input massal.
 */
class OfferingGeneratorService
{
    public function __construct(
        private AuditLogger $audit,
    ) {}

    /**
     * Hitung pratinjau penawaran otomatis berbasis paket kurikulum semester 1–6 untuk suatu periode.
     *
     * @return array{
     *     term_label: string,
     *     target_semesters: list<int>,
     *     total_matched: int,
     *     new_count: int,
     *     existing_count: int,
     *     classes_covered: int,
     *     by_semester: list<array{semester: int, prodi: string, classes_count: int, courses_count: int, new_count: int}>,
     *     pairs: list<array{course_id: int, class_group_id: int, exists: bool}>
     * }
     */
    public function previewFromCurriculum(Period $period, bool $includeElectives = true, int $maxSemester = 6): array
    {
        $parsed = $period->parsedTerm();
        if ($parsed === null) {
            return [
                'term_label' => $period->name,
                'target_semesters' => [],
                'total_matched' => 0,
                'new_count' => 0,
                'existing_count' => 0,
                'classes_covered' => 0,
                'by_semester' => [],
                'pairs' => [],
            ];
        }

        $isGanjil = $parsed['term'] === 'ganjil';
        $periodYear = $parsed['year'];
        $targetSemesters = array_values(array_filter(
            range($isGanjil ? 1 : 2, min(8, $maxSemester), 2),
            static fn (int $sem): bool => $sem >= 1,
        ));

        $activeClasses = ClassGroup::query()
            ->where('is_active', true)
            ->whereNotNull('cohort_year')
            ->orderedForSelection()
            ->get()
            ->reject(fn (ClassGroup $class): bool => $class->isRepeat())
            ->values();

        $coursesBySemester = Course::query()
            ->whereIn('semester', $targetSemesters)
            ->orderBy('code')
            ->get()
            ->groupBy('semester');

        $existingKeys = CourseOffering::query()
            ->whereBelongsTo($period)
            ->get(['course_id', 'class_group_id'])
            ->mapWithKeys(fn (CourseOffering $offering): array => [$offering->course_id.':'.$offering->class_group_id => true])
            ->all();

        $cohortCurricula = $this->cohortCurriculumMap();

        $pairs = [];
        $summaryBuckets = [];
        $coveredClassIds = [];
        $newCount = 0;
        $existingCount = 0;

        foreach ($activeClasses as $class) {
            $sem = (($periodYear - (int) $class->cohort_year) * 2) + ($isGanjil ? 1 : 2);
            if ($sem < 1 || $sem > $maxSemester || ! in_array($sem, $targetSemesters, true)) {
                continue;
            }

            if ($class->courseTrack() === 'pilihan' && ! $includeElectives) {
                continue;
            }

            $matched = $this->coursesForClass($class, $sem, $coursesBySemester->get($sem, collect()), $cohortCurricula);
            if ($matched->isEmpty()) {
                continue;
            }

            $coveredClassIds[$class->id] = true;
            $prodi = ClassGroup::normalizedProgram($class->study_program) ?? 'Umum';
            $bucketKey = $sem.'|'.$prodi;

            if (! isset($summaryBuckets[$bucketKey])) {
                $summaryBuckets[$bucketKey] = [
                    'semester' => $sem,
                    'prodi' => $prodi,
                    'class_ids' => [],
                    'course_ids' => [],
                    'new_count' => 0,
                ];
            }
            $summaryBuckets[$bucketKey]['class_ids'][$class->id] = true;

            foreach ($matched as $course) {
                $exists = isset($existingKeys[$course->id.':'.$class->id]);
                if ($exists) {
                    $existingCount++;
                } else {
                    $newCount++;
                    $summaryBuckets[$bucketKey]['new_count']++;
                }

                $summaryBuckets[$bucketKey]['course_ids'][$course->id] = true;
                $pairs[] = [
                    'course_id' => $course->id,
                    'class_group_id' => $class->id,
                    'exists' => $exists,
                ];
            }
        }

        usort($summaryBuckets, fn (array $a, array $b): int => [$a['semester'], $a['prodi']] <=> [$b['semester'], $b['prodi']]);

        $bySemester = array_map(fn (array $bucket): array => [
            'semester' => $bucket['semester'],
            'prodi' => $bucket['prodi'],
            'classes_count' => count($bucket['class_ids']),
            'courses_count' => count($bucket['course_ids']),
            'new_count' => $bucket['new_count'],
        ], $summaryBuckets);

        return [
            'term_label' => ($isGanjil ? 'Ganjil' : 'Genap').' '.$periodYear.'/'.($periodYear + 1),
            'target_semesters' => $targetSemesters,
            'total_matched' => count($pairs),
            'new_count' => $newCount,
            'existing_count' => $existingCount,
            'classes_covered' => count($coveredClassIds),
            'by_semester' => $bySemester,
            'pairs' => $pairs,
        ];
    }

    /**
     * Buat penawaran perkuliahan otomatis dari paket kurikulum pada periode terpilih (idempoten).
     *
     * @return array{created: int, skipped: int, classes_covered: int}
     */
    public function generateFromCurriculum(Period $period, bool $includeElectives = true, int $maxSemester = 6): array
    {
        $preview = $this->previewFromCurriculum($period, $includeElectives, $maxSemester);
        $created = 0;
        $skipped = 0;

        DB::transaction(function () use ($period, $preview, &$created, &$skipped): void {
            foreach ($preview['pairs'] as $pair) {
                $offering = CourseOffering::query()->firstOrCreate([
                    'period_id' => $period->id,
                    'course_id' => $pair['course_id'],
                    'class_group_id' => $pair['class_group_id'],
                ]);

                if ($offering->wasRecentlyCreated) {
                    $created++;
                } else {
                    $skipped++;
                }
            }

            if ($created > 0) {
                $this->audit->log('course_offering.auto_generated', $period, null, [
                    'period_id' => $period->id,
                    'created' => $created,
                    'skipped' => $skipped,
                    'classes_covered' => $preview['classes_covered'],
                ]);
            }
        });

        return [
            'created' => $created,
            'skipped' => $skipped,
            'classes_covered' => $preview['classes_covered'],
        ];
    }

    /**
     * Pratinjau penyalinan penawaran dari semester sumber (opsional menggeser angkatan secara otomatis).
     *
     * @return array{
     *     year_delta: int,
     *     matched_count: int,
     *     new_count: int,
     *     existing_count: int,
     *     unmatched_classes: list<string>,
     *     items: list<array{source_offering_id: int, course_id: int, target_class_id: int, exists: bool}>
     * }
     */
    public function previewCopyFromPeriod(Period $source, Period $target, bool $shiftCohort = true): array
    {
        $sourceTerm = $source->parsedTerm();
        $targetTerm = $target->parsedTerm();
        $yearDelta = ($shiftCohort && $sourceTerm !== null && $targetTerm !== null)
            ? ($targetTerm['year'] - $sourceTerm['year'])
            : 0;

        $activeClasses = ClassGroup::query()
            ->where('is_active', true)
            ->orderedForSelection()
            ->get();

        $existingKeys = CourseOffering::query()
            ->whereBelongsTo($target)
            ->get(['course_id', 'class_group_id'])
            ->mapWithKeys(fn (CourseOffering $offering): array => [$offering->course_id.':'.$offering->class_group_id => true])
            ->all();

        $sourceOfferings = CourseOffering::query()
            ->whereBelongsTo($source)
            ->with(['classGroup', 'course'])
            ->get()
            ->reject(fn (CourseOffering $offering): bool => $offering->classGroup === null || $offering->classGroup->isRepeat())
            ->values();

        $resolvedTargets = [];
        $unmatched = [];
        $items = [];
        $newCount = 0;
        $existingCount = 0;

        foreach ($sourceOfferings as $offering) {
            $sourceClass = $offering->classGroup;
            if (! array_key_exists($sourceClass->id, $resolvedTargets)) {
                $resolvedTargets[$sourceClass->id] = $this->resolveTargetClass($sourceClass, $yearDelta, $activeClasses);
            }

            $targetClass = $resolvedTargets[$sourceClass->id];
            if ($targetClass === null) {
                $unmatched[$sourceClass->name] = true;

                continue;
            }

            $exists = isset($existingKeys[$offering->course_id.':'.$targetClass->id]);
            if ($exists) {
                $existingCount++;
            } else {
                $newCount++;
            }

            $items[] = [
                'source_offering_id' => $offering->id,
                'course_id' => $offering->course_id,
                'target_class_id' => $targetClass->id,
                'exists' => $exists,
            ];
        }

        return [
            'year_delta' => $yearDelta,
            'matched_count' => count($items),
            'new_count' => $newCount,
            'existing_count' => $existingCount,
            'unmatched_classes' => array_keys($unmatched),
            'items' => $items,
        ];
    }

    /**
     * Salin penawaran dari semester sumber ke semester tujuan dengan pergeseran angkatan dan opsi salin tim pengajar.
     *
     * @return array{created: int, skipped: int, lecturers_copied: int, unmatched_classes: list<string>}
     */
    public function copyFromPeriod(Period $source, Period $target, bool $shiftCohort = true, bool $copyLecturers = false): array
    {
        $preview = $this->previewCopyFromPeriod($source, $target, $shiftCohort);
        $sourceAssignments = $copyLecturers
            ? TeachingAssignment::query()
                ->whereIn('course_offering_id', array_column($preview['items'], 'source_offering_id'))
                ->orderBy('id')
                ->get()
                ->groupBy('course_offering_id')
            : collect();

        $created = 0;
        $skipped = 0;
        $lecturersCopied = 0;

        DB::transaction(function () use ($source, $target, $preview, $shiftCohort, $copyLecturers, $sourceAssignments, &$created, &$skipped, &$lecturersCopied): void {
            foreach ($preview['items'] as $item) {
                $offering = CourseOffering::query()->firstOrCreate([
                    'period_id' => $target->id,
                    'course_id' => $item['course_id'],
                    'class_group_id' => $item['target_class_id'],
                ]);

                if ($offering->wasRecentlyCreated) {
                    $created++;

                    if ($copyLecturers) {
                        $rows = $sourceAssignments->get($item['source_offering_id'], collect());
                        $lead = $rows->firstWhere('role', TeachingRole::Lead);
                        $partner = $rows->firstWhere('role', TeachingRole::Partner);

                        foreach (array_filter([$lead, $partner]) as $assignment) {
                            $createdAssignment = TeachingAssignment::query()->firstOrCreate(
                                [
                                    'course_offering_id' => $offering->id,
                                    'lecturer_id' => $assignment->lecturer_id,
                                    'phase' => $assignment->phase,
                                ],
                                ['role' => $assignment->role],
                            );
                            if ($createdAssignment->wasRecentlyCreated) {
                                $lecturersCopied++;
                            }
                        }
                    }
                } else {
                    $skipped++;
                }
            }

            if ($created > 0) {
                $this->audit->log('course_offering.copied_from_period', $target, null, [
                    'source_period_id' => $source->id,
                    'target_period_id' => $target->id,
                    'shift_cohort' => $shiftCohort,
                    'copy_lecturers' => $copyLecturers,
                    'created' => $created,
                    'skipped' => $skipped,
                    'lecturers_copied' => $lecturersCopied,
                ]);
            }
        });

        return [
            'created' => $created,
            'skipped' => $skipped,
            'lecturers_copied' => $lecturersCopied,
            'unmatched_classes' => $preview['unmatched_classes'],
        ];
    }

    /**
     * Buat penawaran massal untuk kombinasi banyak kelas × banyak mata kuliah (mis. kelas mengulang / pengecualian).
     *
     * @param  list<int>  $courseIds
     * @param  list<int>  $classGroupIds
     * @return array{created: int, skipped: int}
     */
    public function bulkCreate(Period $period, array $courseIds, array $classGroupIds): array
    {
        $created = 0;
        $skipped = 0;

        DB::transaction(function () use ($period, $courseIds, $classGroupIds, &$created, &$skipped): void {
            foreach (array_unique($classGroupIds) as $classGroupId) {
                foreach (array_unique($courseIds) as $courseId) {
                    $offering = CourseOffering::query()->firstOrCreate([
                        'period_id' => $period->id,
                        'course_id' => (int) $courseId,
                        'class_group_id' => (int) $classGroupId,
                    ]);

                    if ($offering->wasRecentlyCreated) {
                        $created++;
                    } else {
                        $skipped++;
                    }
                }
            }

            if ($created > 0) {
                $this->audit->log('course_offering.bulk_created', $period, null, [
                    'period_id' => $period->id,
                    'courses_count' => count(array_unique($courseIds)),
                    'classes_count' => count(array_unique($classGroupIds)),
                    'created' => $created,
                    'skipped' => $skipped,
                ]);
            }
        });

        return [
            'created' => $created,
            'skipped' => $skipped,
        ];
    }

    /**
     * Peta kurikulum dominan per (program_studi, angkatan) dari penawaran historis agar angkatan tetap konsisten.
     *
     * @return array<string, int>
     */
    private function cohortCurriculumMap(): array
    {
        $rows = DB::table('course_offerings')
            ->join('class_groups', 'class_groups.id', '=', 'course_offerings.class_group_id')
            ->join('courses', 'courses.id', '=', 'course_offerings.course_id')
            ->whereNull('class_groups.deleted_at')
            ->whereNull('courses.deleted_at')
            ->whereNotNull('class_groups.cohort_year')
            ->whereNotNull('courses.curriculum')
            ->select([
                'class_groups.name as class_name',
                'class_groups.study_program',
                'class_groups.cohort_year',
                'courses.curriculum',
            ])
            ->get();

        $counts = [];
        foreach ($rows as $row) {
            $cur = $this->extractCurriculumYear(is_string($row->curriculum) ? $row->curriculum : null);
            if (ClassGroup::isRepeatClass((string) $row->class_name) || $cur === null) {
                continue;
            }
            $prodi = ClassGroup::normalizedProgram($row->study_program) ?? 'Umum';
            $key = $prodi.'|'.$row->cohort_year;
            $counts[$key][$cur] = ($counts[$key][$cur] ?? 0) + 1;
        }

        $result = [];
        foreach ($counts as $key => $histogram) {
            arsort($histogram);
            $result[$key] = (int) array_key_first($histogram);
        }

        return $result;
    }

    /**
     * Pilih daftar mata kuliah paket semester untuk satu kelas sesuai prodi, jalur, dan kurikulum angkatannya.
     *
     * @param  Collection<int, Course>  $candidates
     * @param  array<string, int>  $cohortCurricula
     * @return Collection<int, Course>
     */
    private function coursesForClass(ClassGroup $class, int $semester, Collection $candidates, array $cohortCurricula): Collection
    {
        $classProgram = ClassGroup::normalizedProgram($class->study_program);
        $allowedTracks = $class->allowedCourseTracks();

        $filtered = $candidates->filter(function (Course $course) use ($semester, $classProgram, $allowedTracks): bool {
            if ((int) $course->semester !== $semester) {
                return false;
            }

            $courseProgram = ClassGroup::normalizedProgram($course->study_program);
            if ($courseProgram !== null && $classProgram !== null && $courseProgram !== $classProgram) {
                return false;
            }

            $track = $course->track ?? 'regular';

            return in_array($track, $allowedTracks, true);
        })->values();

        if ($filtered->isEmpty()) {
            return $filtered;
        }

        $numericCurricula = $filtered
            ->map(fn (Course $course): ?int => $this->extractCurriculumYear($course->curriculum))
            ->filter(fn (?int $value): bool => $value !== null)
            ->unique()
            ->sortDesc()
            ->values();

        $chosenCurriculum = null;
        if ($numericCurricula->isNotEmpty()) {
            $cohortKey = ($classProgram ?? 'Umum').'|'.$class->cohort_year;
            $prior = $cohortCurricula[$cohortKey] ?? null;

            if ($prior !== null && $numericCurricula->contains($prior)) {
                $chosenCurriculum = $prior;
            } else {
                $chosenCurriculum = $numericCurricula->first(fn (int $cur): bool => $cur <= (int) $class->cohort_year)
                    ?? $numericCurricula->last();
            }
        }

        $versioned = $chosenCurriculum !== null
            ? $filtered->filter(fn (Course $course): bool => $this->extractCurriculumYear($course->curriculum) === $chosenCurriculum)->values()
            : collect();

        $versionedNames = $versioned
            ->map(fn (Course $course): string => Str::lower(Str::squish($course->name)))
            ->all();

        $unversioned = $filtered
            ->filter(fn (Course $course): bool => $this->extractCurriculumYear($course->curriculum) === null
                && ! in_array(Str::lower(Str::squish($course->name)), $versionedNames, true))
            ->values();

        return $versioned->merge($unversioned)->values();
    }

    /**
     * Ekstrak tahun kurikulum 4 digit dari string kurikulum (mis. "2025", "K2025", "Kurikulum 2021").
     */
    private function extractCurriculumYear(?string $curriculum): ?int
    {
        if ($curriculum === null) {
            return null;
        }

        $trimmed = trim($curriculum);
        if ($trimmed === '') {
            return null;
        }

        if (is_numeric($trimmed)) {
            return (int) $trimmed;
        }

        if (preg_match('/(?:^|[^0-9])(19\d{2}|20\d{2}|21\d{2})(?:[^0-9]|$)/', $trimmed, $match) === 1) {
            return (int) $match[1];
        }

        return null;
    }

    /**
     * @param  Collection<int, ClassGroup>  $activeClasses
     */
    private function resolveTargetClass(ClassGroup $sourceClass, int $yearDelta, Collection $activeClasses): ?ClassGroup
    {
        if ($yearDelta === 0) {
            return $activeClasses->firstWhere('id', $sourceClass->id);
        }

        if ($sourceClass->cohort_year === null) {
            return null;
        }

        $targetCohort = (int) $sourceClass->cohort_year + $yearDelta;
        $sourceProgram = ClassGroup::normalizedProgram($sourceClass->study_program);

        $expectedName = trim((string) preg_replace(
            '/\b'.preg_quote((string) $sourceClass->cohort_year, '/').'\b/',
            (string) $targetCohort,
            $sourceClass->name,
        ));

        return $activeClasses->first(function (ClassGroup $candidate) use ($targetCohort, $sourceProgram, $expectedName): bool {
            if ((int) $candidate->cohort_year !== $targetCohort) {
                return false;
            }

            if (ClassGroup::normalizedProgram($candidate->study_program) !== $sourceProgram) {
                return false;
            }

            return Str::lower(Str::squish($candidate->name)) === Str::lower(Str::squish($expectedName));
        });
    }
}
