<?php

namespace App\Models\Academic;

use App\Enums\ScheduleVersionStatus;
use App\Models\Lecturer\LecturerLoadTarget;
use App\Models\Scheduling\ScheduleVersion;
use App\Models\Scheduling\SchedulingRule;
use Database\Factories\PeriodFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Periode/semester akademik, mis. "Ganjil 2026/2027".
 */
#[Fillable(['name', 'start_date', 'end_date', 'timezone', 'uts_start', 'uts_end', 'uas_start', 'uas_end', 'is_active', 'active_draft_version_id'])]
class Period extends Model
{
    /** @use HasFactory<PeriodFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'uts_start' => 'date',
            'uts_end' => 'date',
            'uas_start' => 'date',
            'uas_end' => 'date',
            'is_active' => 'boolean',
            'active_draft_version_id' => 'integer',
        ];
    }

    /**
     * @return HasMany<CalendarException, $this>
     */
    public function calendarExceptions(): HasMany
    {
        return $this->hasMany(CalendarException::class);
    }

    /**
     * @return HasMany<TimeSlot, $this>
     */
    public function timeSlots(): HasMany
    {
        return $this->hasMany(TimeSlot::class);
    }

    /**
     * @return HasMany<SchedulingRule, $this>
     */
    public function schedulingRules(): HasMany
    {
        return $this->hasMany(SchedulingRule::class);
    }

    /**
     * @return HasMany<CourseOffering, $this>
     */
    public function courseOfferings(): HasMany
    {
        return $this->hasMany(CourseOffering::class);
    }

    /**
     * @return HasMany<ScheduleVersion, $this>
     */
    public function scheduleVersions(): HasMany
    {
        return $this->hasMany(ScheduleVersion::class);
    }

    /**
     * @return HasMany<LecturerLoadTarget, $this>
     */
    public function loadTargets(): HasMany
    {
        return $this->hasMany(LecturerLoadTarget::class);
    }

    /**
     * Salin target dan batas maksimum SKS dosen dari periode sumber ke periode ini tanpa menimpa yang sudah ada.
     */
    public function copyLoadTargetsFrom(?self $preferredSource = null): int
    {
        $source = null;

        if ($preferredSource !== null && $preferredSource->id !== $this->id && $preferredSource->loadTargets()->exists()) {
            $source = $preferredSource;
        }

        if ($source === null) {
            $source = static::query()
                ->whereKeyNot($this->id)
                ->whereHas('loadTargets')
                ->latest('start_date')
                ->latest('id')
                ->first();
        }

        if ($source === null) {
            return 0;
        }

        $copied = 0;
        $targets = $source->loadTargets()
            ->orderBy('id')
            ->get(['lecturer_id', 'target_sks', 'min_sks', 'max_sks']);

        foreach ($targets as $target) {
            $record = $this->loadTargets()->firstOrCreate(
                ['lecturer_id' => $target->lecturer_id],
                [
                    'target_sks' => $target->target_sks,
                    'min_sks' => $target->min_sks,
                    'max_sks' => $target->max_sks,
                ],
            );

            if ($record->wasRecentlyCreated) {
                $copied++;
            }
        }

        return $copied;
    }

    /**
     * Periksa apakah sudah ada periode lain dengan nama yang sama (tidak peka huruf besar/kecil & spasi ganda).
     */
    public static function hasDuplicateName(string $name, ?int $ignoreId = null): bool
    {
        $normalized = Str::lower(Str::squish($name));

        if ($normalized === '') {
            return false;
        }

        return static::query()
            ->when($ignoreId !== null, fn (Builder $query): Builder => $query->whereKeyNot($ignoreId))
            ->get(['id', 'name'])
            ->contains(fn (self $period): bool => Str::lower(Str::squish((string) $period->name)) === $normalized);
    }

    /**
     * @return BelongsTo<ScheduleVersion, $this>
     */
    public function activeDraftVersion(): BelongsTo
    {
        return $this->belongsTo(ScheduleVersion::class, 'active_draft_version_id');
    }

    /**
     * Draf kerja utama yang dipilih untuk periode ini, atau draf terbaru jika belum ditetapkan.
     */
    public function resolveActiveDraft(): ?ScheduleVersion
    {
        if ($this->active_draft_version_id !== null) {
            $active = $this->scheduleVersions()
                ->whereKey($this->active_draft_version_id)
                ->whereIn('status', [ScheduleVersionStatus::Draft, ScheduleVersionStatus::Ready])
                ->first();

            if ($active !== null) {
                return $active;
            }
        }

        return $this->scheduleVersions()
            ->whereIn('status', [ScheduleVersionStatus::Draft, ScheduleVersionStatus::Ready])
            ->latest('version_no')
            ->first();
    }

    /**
     * Urai jenis semester (ganjil/genap) dan tahun ajaran awal dari nama atau tanggal periode.
     *
     * @return array{term: 'ganjil'|'genap', year: int}|null
     */
    public static function parseTermFromStrings(string $name, ?string $startDate = null): ?array
    {
        if (preg_match('/\b(ganjil|genap)\b/i', $name, $termMatch) === 1) {
            $term = strtolower($termMatch[1]) === 'ganjil' ? 'ganjil' : 'genap';

            if (preg_match('/\b(\d{4})\s*[\/\-]\s*(\d{2,4})\b/', $name, $rangeMatch) === 1) {
                return [
                    'term' => $term,
                    'year' => (int) $rangeMatch[1],
                ];
            }

            if (preg_match('/\b(\d{4})\b/', $name, $singleYearMatch) === 1) {
                $year = (int) $singleYearMatch[1];

                return [
                    'term' => $term,
                    'year' => $term === 'genap' ? $year - 1 : $year,
                ];
            }
        }

        if ($startDate !== null && preg_match('/^(\d{4})-(\d{2})-/', $startDate, $dateMatch) === 1) {
            $year = (int) $dateMatch[1];
            $month = (int) $dateMatch[2];
            if ($month >= 7) {
                return ['term' => 'ganjil', 'year' => $year];
            }

            return ['term' => 'genap', 'year' => $year - 1];
        }

        return null;
    }

    /**
     * Jenis semester dan tahun ajaran awal periode ini.
     *
     * @return array{term: 'ganjil'|'genap', year: int}|null
     */
    public function parsedTerm(): ?array
    {
        return static::parseTermFromStrings((string) $this->name, $this->start_date?->toDateString());
    }

    /**
     * Saran nama dan rentang tanggal default untuk semester berikutnya.
     *
     * @return array{name: string, start_date: string, end_date: string}
     */
    public function nextTermSuggestion(): array
    {
        $parsed = $this->parsedTerm();
        if ($parsed === null) {
            $year = (int) now()->year;

            return [
                'name' => 'Ganjil '.$year.'/'.($year + 1),
                'start_date' => $year.'-09-01',
                'end_date' => ($year + 1).'-01-15',
            ];
        }

        if ($parsed['term'] === 'ganjil') {
            $year = $parsed['year'];

            return [
                'name' => 'Genap '.$year.'/'.($year + 1),
                'start_date' => ($year + 1).'-02-02',
                'end_date' => ($year + 1).'-06-20',
            ];
        }

        $nextYear = $parsed['year'] + 1;

        return [
            'name' => 'Ganjil '.$nextYear.'/'.($nextYear + 1),
            'start_date' => $nextYear.'-09-01',
            'end_date' => ($nextYear + 1).'-01-15',
        ];
    }

    /**
     * Periode yang sedang aktif.
     */
    #[Scope]
    protected function active(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
