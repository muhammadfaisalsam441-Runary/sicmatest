<?php

namespace App\Models\Academic;

use App\Models\Reservation\Reservation;
use App\Models\Scheduling\ScheduleSession;
use App\Models\User\ClassRepresentative;
use App\Models\User\KetiApplication;
use Closure;
use Database\Factories\ClassGroupFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * Kelas (rombel) yang diwakili seorang Keti, mis. "Tekom C".
 */
#[Fillable(['code', 'name', 'study_program', 'cohort_year', 'student_count', 'is_active'])]
class ClassGroup extends Model
{
    /** @use HasFactory<ClassGroupFactory> */
    use HasFactory, SoftDeletes;

    /**
     * Panjang maksimum kolom `class_groups.code` di database.
     */
    public const int MAX_CODE_LENGTH = 40;

    /**
     * Deteksi apakah nama kelas merupakan kelas mengulang (mis. "ULANG", "PTIK U 21", "TEKOM U 2022").
     */
    public static function isRepeatClass(?string $name): bool
    {
        return $name !== null && preg_match('/\bULANG\b|\bU\s+\d{2,4}\b/i', $name) === 1;
    }

    /**
     * Apakah kelas ini merupakan kelas mengulang.
     */
    public function isRepeat(): bool
    {
        return static::isRepeatClass($this->name);
    }

    /**
     * Deteksi apakah nama kelas merupakan kelas pilihan/peminatan/elektif (mis. "PTIK Pilihan A 2024", "TEKOM Pilihan B 2024").
     */
    public static function isElectiveClass(?string $name): bool
    {
        return $name !== null && preg_match('/\b(PILIHAN|PEMINATAN|ELEKTIF)\b/i', $name) === 1;
    }

    /**
     * Apakah kelas ini merupakan kelas pilihan/peminatan/elektif.
     */
    public function isElective(): bool
    {
        return static::isElectiveClass($this->name);
    }

    /**
     * Apakah kelas ini dikecualikan dari batas beban mata kuliah harian (mengulang atau pilihan).
     */
    public function isExemptFromDailyLimit(): bool
    {
        return $this->isRepeat() || $this->isElective();
    }

    /**
     * Bentuk kode dasar kelas dengan batas panjang tertentu tanpa menggandakan tahun angkatan.
     */
    public static function baseCode(string $name, ?int $cohortYear = null, int $maxLength = self::MAX_CODE_LENGTH): string
    {
        $limit = max(1, min(self::MAX_CODE_LENGTH, $maxLength));
        $cleanName = Str::squish($name);
        $hasTrailingYear = $cohortYear !== null && preg_match('/\b'.preg_quote((string) $cohortYear, '/').'\b$/', $cleanName) === 1;

        if ($cohortYear !== null && ! $hasTrailingYear) {
            $yearSuffix = '-'.$cohortYear;
            $nameSlug = Str::upper(Str::slug($cleanName));
            $maxNameLength = $limit - strlen($yearSuffix);

            if ($maxNameLength >= 1) {
                $trimmedName = rtrim(substr($nameSlug, 0, $maxNameLength), '-');
                $base = ($trimmedName !== '' ? $trimmedName : substr('KELAS', 0, $maxNameLength)).$yearSuffix;
            } else {
                $base = substr($nameSlug !== '' ? $nameSlug : 'KELAS', 0, $limit);
            }
        } else {
            $base = Str::upper(Str::slug($cleanName));
            if ($base === '') {
                $base = 'KELAS'.($cohortYear !== null ? '-'.$cohortYear : '');
            }

            if (strlen($base) > $limit) {
                if ($cohortYear !== null && str_ends_with($base, '-'.$cohortYear)) {
                    $yearSuffix = '-'.$cohortYear;
                    $maxPrefix = $limit - strlen($yearSuffix);

                    if ($maxPrefix >= 1) {
                        $prefix = substr($base, 0, -strlen($yearSuffix));
                        $trimmedPrefix = rtrim(substr($prefix, 0, $maxPrefix), '-');
                        $base = ($trimmedPrefix !== '' ? $trimmedPrefix : substr('KELAS', 0, $maxPrefix)).$yearSuffix;
                    } else {
                        $base = rtrim(substr($base, 0, $limit), '-');
                    }
                } else {
                    $base = rtrim(substr($base, 0, $limit), '-');
                }
            }
        }

        $result = rtrim(substr($base, 0, $limit), '-');

        return $result !== '' ? $result : substr('KELAS', 0, $limit);
    }

    /**
     * Format kode kelas unik (maks. 40 karakter) tanpa menggandakan tahun angkatan jika sudah ada di nama kelas.
     */
    public static function formatCode(string $name, ?int $cohortYear = null, ?int $ignoreId = null): string
    {
        $code = static::baseCode($name, $cohortYear, self::MAX_CODE_LENGTH);
        $suffix = 2;

        while (static::withTrashed()
            ->where('code', $code)
            ->when($ignoreId !== null, fn ($query) => $query->where('id', '!=', $ignoreId))
            ->exists()) {
            $tag = '-'.($ignoreId !== null && $suffix === 2 ? $ignoreId : $suffix);
            $baseForTag = static::baseCode($name, $cohortYear, max(1, self::MAX_CODE_LENGTH - strlen($tag)));
            $code = $baseForTag.$tag;
            $suffix++;
        }

        return $code;
    }

    /**
     * Format label tampilan program studi dari nama atau kode tersimpan.
     */
    public static function studyProgramLabel(string $name): string
    {
        return match ($name) {
            'PTIK', 'Pendidikan Teknik Informatika dan Komputer' => 'PTIK (Pend. Teknik Informatika dan Komputer)',
            'TEKOM', 'Teknik Komputer' => 'TEKOM (Teknik Komputer)',
            default => $name,
        };
    }

    /**
     * Singkatan ringkas program studi untuk tampilan tabel dan filter (PTIK, TEKOM, atau nama asal).
     */
    public static function shortProgram(?string $program): string
    {
        if ($program === null || trim($program) === '') {
            return 'Umum';
        }

        return match (Str::upper(trim($program))) {
            'PTIK', 'PENDIDIKAN TEKNIK INFORMATIKA DAN KOMPUTER' => 'PTIK',
            'TEKOM', 'TEKNIK KOMPUTER' => 'TEKOM',
            default => trim($program),
        };
    }

    /**
     * Normalisasikan nama/kode prodi ke nama resmi yang konsisten.
     */
    public static function normalizedProgram(?string $program): ?string
    {
        if ($program === null) {
            return null;
        }

        $trimmed = trim($program);
        if ($trimmed === '') {
            return null;
        }

        return match (Str::upper($trimmed)) {
            'PTIK', 'PENDIDIKAN TEKNIK INFORMATIKA DAN KOMPUTER' => 'Pendidikan Teknik Informatika dan Komputer',
            'TEKOM', 'TEKNIK KOMPUTER' => 'Teknik Komputer',
            default => $trimmed,
        };
    }

    /**
     * Turunkan jalur/konsentrasi kelas dari nama rombel (reguler, pilihan, ES, JDF, atau SC).
     */
    public static function inferTrackFromName(string $name): string
    {
        $upper = Str::upper(Str::squish($name));

        return match (true) {
            str_contains($upper, 'PILIHAN') => 'pilihan',
            preg_match('/\bES(?:[-\s]|$)/', $upper) === 1 => 'es',
            preg_match('/\bJDF(?:[-\s]|$)/', $upper) === 1 => 'jdf',
            preg_match('/\bSC(?:[-\s]|$)/', $upper) === 1 => 'sc',
            default => 'regular',
        };
    }

    /**
     * Jalur kelas ini (reguler, pilihan, es, jdf, sc).
     */
    public function courseTrack(): string
    {
        return static::inferTrackFromName((string) $this->name);
    }

    /**
     * Daftar jalur mata kuliah yang berhak diambil kelas ini pada semester regulernya.
     *
     * @return list<string>
     */
    public function allowedCourseTracks(): array
    {
        return match ($this->courseTrack()) {
            'pilihan' => ['pilihan'],
            'es' => ['regular', 'es'],
            'jdf' => ['regular', 'jdf'],
            'sc' => ['regular', 'sc'],
            default => ['regular'],
        };
    }

    /**
     * Cocokkan program studi termasuk padanan singkatan dan nama lengkapnya.
     *
     * @param  Builder<ClassGroup>  $query
     * @return Builder<ClassGroup>
     */
    public function scopeWhereStudyProgramMatches(Builder $query, string $prodi): Builder
    {
        $ptik = ['PTIK', 'Pendidikan Teknik Informatika dan Komputer'];
        $tekom = ['TEKOM', 'Teknik Komputer'];

        if (in_array($prodi, $ptik, true)) {
            return $query->whereIn('study_program', $ptik);
        }

        if (in_array($prodi, $tekom, true)) {
            return $query->whereIn('study_program', $tekom);
        }

        return $query->where(fn (Builder $q): Builder => $q
            ->where('study_program', $prodi)
            ->orWhere('study_program', 'like', "%{$prodi}%"));
    }

    /**
     * Urutkan kelas untuk pilihan dropdown: PTIK lalu TEKOM, angkatan terbaru dulu, reguler sebelum Pilihan/ULANG, lalu A–Z.
     *
     * @param  Builder<ClassGroup>  $query
     * @return Builder<ClassGroup>
     */
    public function scopeOrderedForSelection(Builder $query): Builder
    {
        return $query
            ->orderByRaw("CASE
                WHEN study_program IN ('PTIK', 'Pendidikan Teknik Informatika dan Komputer') THEN 0
                WHEN study_program IN ('TEKOM', 'Teknik Komputer') THEN 1
                WHEN study_program IS NOT NULL AND study_program != '' THEN 2
                ELSE 3
            END")
            ->orderBy('study_program')
            ->orderByRaw('CASE WHEN cohort_year IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('cohort_year')
            ->orderByRaw("CASE
                WHEN LOWER(name) LIKE '%ulang%' OR LOWER(name) LIKE '% u %' THEN 2
                WHEN LOWER(name) LIKE '%pilihan%' THEN 1
                ELSE 0
            END")
            ->orderBy('name');
    }

    /**
     * Kelompokkan daftar kelas terurut menjadi array bertingkat untuk `<optgroup>`.
     *
     * @param  iterable<int, ClassGroup>  $classes
     * @param  (Closure(ClassGroup): string)|null  $labelFormatter
     * @return array<string, array<int, string>>
     */
    public static function groupedOptions(iterable $classes, ?Closure $labelFormatter = null): array
    {
        $grouped = [];

        foreach ($classes as $class) {
            $program = trim((string) $class->study_program);
            $shortProgram = match ($program) {
                'PTIK', 'Pendidikan Teknik Informatika dan Komputer' => 'PTIK',
                'TEKOM', 'Teknik Komputer' => 'TEKOM',
                '' => 'Lainnya',
                default => $program,
            };

            $groupLabel = $class->cohort_year !== null
                ? "{$shortProgram} — Angkatan {$class->cohort_year}"
                : $shortProgram;

            $grouped[$groupLabel][$class->id] = $labelFormatter !== null
                ? $labelFormatter($class)
                : $class->name;
        }

        return $grouped;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cohort_year' => 'integer',
            'student_count' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<ClassRepresentative, $this>
     */
    public function representatives(): HasMany
    {
        return $this->hasMany(ClassRepresentative::class);
    }

    /**
     * @return HasMany<KetiApplication, $this>
     */
    public function ketiApplications(): HasMany
    {
        return $this->hasMany(KetiApplication::class);
    }

    /**
     * @return HasMany<CourseOffering, $this>
     */
    public function courseOfferings(): HasMany
    {
        return $this->hasMany(CourseOffering::class);
    }

    /**
     * @return HasMany<Reservation, $this>
     */
    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    /**
     * @return BelongsToMany<ScheduleSession, $this>
     */
    public function scheduleSessions(): BelongsToMany
    {
        return $this->belongsToMany(ScheduleSession::class, 'session_participants');
    }
}
