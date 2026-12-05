<?php

namespace App\Models\Academic;

use App\Models\Lecturer\LecturerExpertise;
use Database\Factories\CourseFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Mata kuliah.
 */
#[Fillable(['code', 'name', 'sks', 'curriculum', 'study_program', 'semester', 'track'])]
class Course extends Model
{
    /** @use HasFactory<CourseFactory> */
    use HasFactory, SoftDeletes;

    /**
     * Daftar jalur/kategori mata kuliah untuk paket semester otomatis.
     *
     * @var array<string, string>
     */
    public const array TRACKS = [
        'regular' => 'Wajib Reguler',
        'pilihan' => 'Pilihan',
        'es' => 'Konsentrasi ES',
        'jdf' => 'Konsentrasi JDF',
        'sc' => 'Konsentrasi SC',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sks' => 'integer',
            'semester' => 'integer',
        ];
    }

    /**
     * Turunkan kurikulum, program studi, dan semester dari pola kode MK UNM JTIK.
     *
     * @return array{curriculum: ?string, study_program: ?string, semester: ?int}
     */
    public static function inferFromCode(string $code): array
    {
        $normalized = Str::upper(trim($code));

        if (preg_match('/^25B09[A-Z]+\d{2}([1-8])\d{2}$/', $normalized, $match) === 1) {
            return [
                'curriculum' => '2025',
                'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
                'semester' => (int) $match[1],
            ];
        }

        if (preg_match('/^25B10[A-Z]+\d{2}([1-8])\d{2}$/', $normalized, $match) === 1) {
            return [
                'curriculum' => '2025',
                'study_program' => 'Teknik Komputer',
                'semester' => (int) $match[1],
            ];
        }

        if (str_starts_with($normalized, '25X00')) {
            return [
                'curriculum' => '2025',
                'study_program' => null,
                'semester' => null,
            ];
        }

        if (preg_match('/^(\d{2})B33C([1-8])\d{2}$/', $normalized, $match) === 1) {
            return [
                'curriculum' => '20'.$match[1],
                'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
                'semester' => (int) $match[2],
            ];
        }

        if (preg_match('/^(\d{2})B01C([1-8])\d{2}$/', $normalized, $match) === 1) {
            return [
                'curriculum' => '20'.$match[1],
                'study_program' => 'Teknik Komputer',
                'semester' => (int) $match[2],
            ];
        }

        return [
            'curriculum' => null,
            'study_program' => null,
            'semester' => null,
        ];
    }

    /**
     * Isi otomatis kolom kurikulum, prodi, semester, dan jalur dari kode MK serta penawaran yang sudah ada.
     */
    public static function backfillCurriculumMetadata(): void
    {
        $offeringStats = DB::table('course_offerings')
            ->join('class_groups', 'class_groups.id', '=', 'course_offerings.class_group_id')
            ->join('periods', 'periods.id', '=', 'course_offerings.period_id')
            ->whereNull('class_groups.deleted_at')
            ->select([
                'course_offerings.course_id',
                'class_groups.name as class_name',
                'class_groups.study_program as class_prodi',
                'class_groups.cohort_year',
                'periods.name as period_name',
                'periods.start_date',
            ])
            ->get()
            ->groupBy('course_id');

        static::withTrashed()->get()->each(function (self $course) use ($offeringStats): void {
            $inferred = static::inferFromCode($course->code);
            $rows = $offeringStats->get($course->id, collect())
                ->reject(fn (object $row): bool => ClassGroup::isRepeatClass((string) $row->class_name))
                ->values();

            $curriculum = $course->curriculum ?? $inferred['curriculum'];
            $studyProgram = $course->study_program ?? $inferred['study_program'];
            $semester = $course->semester ?? $inferred['semester'];
            $track = $course->track;

            if ($rows->isNotEmpty()) {
                if ($studyProgram === null) {
                    $programs = $rows
                        ->map(fn (object $row): ?string => ClassGroup::normalizedProgram($row->class_prodi))
                        ->filter()
                        ->unique()
                        ->values();

                    if ($programs->count() === 1) {
                        $studyProgram = $programs->first();
                    }
                }

                if ($semester === null) {
                    $semesters = $rows->map(function (object $row): ?int {
                        if ($row->cohort_year === null) {
                            return null;
                        }
                        $term = Period::parseTermFromStrings((string) $row->period_name, $row->start_date ? (string) $row->start_date : null);
                        if ($term === null) {
                            return null;
                        }
                        $sem = (($term['year'] - (int) $row->cohort_year) * 2) + ($term['term'] === 'ganjil' ? 1 : 2);

                        return ($sem >= 1 && $sem <= 8) ? $sem : null;
                    })->filter()->unique()->values();

                    if ($semesters->count() === 1) {
                        $semester = $semesters->first();
                    }
                }

                if ($curriculum === null) {
                    $maxCohort = (int) $rows->pluck('cohort_year')->filter()->max();
                    if ($maxCohort >= 2026) {
                        $curriculum = '2025';
                    }
                }

                if ($track === null) {
                    $tracks = $rows->map(fn (object $row): string => ClassGroup::inferTrackFromName((string) $row->class_name))->unique()->values();
                    $track = match (true) {
                        $tracks->count() === 1 && $tracks->first() === 'pilihan' => 'pilihan',
                        $tracks->count() === 1 && $tracks->first() === 'es' => 'es',
                        $tracks->count() === 1 && $tracks->first() === 'jdf' => 'jdf',
                        $tracks->count() === 1 && $tracks->first() === 'sc' => 'sc',
                        default => 'regular',
                    };
                }
            }

            if ($track === null) {
                $track = str_contains($course->name, '*') ? 'pilihan' : ($semester !== null ? 'regular' : null);
            }

            if ($curriculum !== $course->curriculum
                || $studyProgram !== $course->study_program
                || $semester !== $course->semester
                || $track !== $course->track) {
                $course->forceFill([
                    'curriculum' => $curriculum,
                    'study_program' => $studyProgram,
                    'semester' => $semester,
                    'track' => $track,
                ])->save();
            }
        });
    }

    /**
     * @return HasMany<CourseOffering, $this>
     */
    public function offerings(): HasMany
    {
        return $this->hasMany(CourseOffering::class);
    }

    /**
     * @return HasMany<LecturerExpertise, $this>
     */
    public function expertises(): HasMany
    {
        return $this->hasMany(LecturerExpertise::class);
    }
}
