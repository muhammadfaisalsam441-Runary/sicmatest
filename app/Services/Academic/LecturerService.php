<?php

namespace App\Services\Academic;

use App\Enums\ImportStatus;
use App\Enums\LecturerHomebase;
use App\Enums\LecturerProfileStatus;
use App\Exceptions\DomainException;
use App\Models\Academic\Course;
use App\Models\Academic\CourseOffering;
use App\Models\Academic\Period;
use App\Models\Lecturer\Lecturer;
use App\Models\Lecturer\LecturerExpertise;
use App\Models\Lecturer\TeachingAssignment;
use App\Models\Scheduling\Import;
use App\Services\Account\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Exception as ReaderException;
use Throwable;

/**
 * Data dosen: simpan profil, masa jabatan pimpinan (B11), target beban, dan impor dari spreadsheet.
 */
class LecturerService
{
    /**
     * Kolom profil yang dicatat di audit log.
     *
     * @var list<string>
     */
    private const AUDITED = ['name', 'nidn', 'nip', 'homebase', 'rank', 'grade', 'functional_position', 'profile_status'];

    /**
     * Kolom data kepegawaian yang hanya diubah bila dikirim formulir.
     *
     * @var list<string>
     */
    private const OPTIONAL = ['nip', 'rank', 'grade', 'functional_position'];

    public function __construct(private AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function save(?Lecturer $lecturer, array $data): Lecturer
    {
        return DB::transaction(function () use ($lecturer, $data): Lecturer {
            $syncCourses = isset($data['course_selection_present']) || array_key_exists('course_ids', $data);
            if ($lecturer !== null && $syncCourses) {
                $lecturer = Lecturer::query()->lockForUpdate()->findOrFail($lecturer->id);
            }
            $before = $lecturer?->only(self::AUDITED);
            $lecturer ??= new Lecturer(['is_active' => true]);

            $lecturer->fill([
                'name' => $data['name'],
                'nidn' => $data['nidn'] ?? null,
                'homebase' => isset($data['homebase']) ? LecturerHomebase::from($data['homebase']) : null,
                'profile_status' => LecturerProfileStatus::from($data['profile_status']),
                ...array_intersect_key($data, array_flip(self::OPTIONAL)),
            ])->save();

            $today = now()->toDateString();
            $yesterday = now()->subDay()->toDateString();

            $terminateTerms = function (?string $exceptPosition = null, bool $includeFuture = false) use ($lecturer, $today, $yesterday): bool {
                $baseQuery = fn () => $lecturer->leadershipTerms()
                    ->when(
                        $includeFuture,
                        fn ($query) => $query->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $today)),
                        fn ($query) => $query->activeOn(now()),
                    )
                    ->when($exceptPosition !== null, fn ($query) => $query->where('position', '!=', $exceptPosition));

                $ended = (clone $baseQuery())->whereDate('valid_from', '<', $today)->update(['valid_to' => $yesterday]);
                $deleted = (clone $baseQuery())->whereDate('valid_from', '>=', $today)->delete();

                return ($ended + $deleted) > 0;
            };

            $hasLeadershipInput = array_key_exists('is_leader', $data) || array_key_exists('leadership_position', $data);
            $isLeader = array_key_exists('is_leader', $data)
                ? filter_var($data['is_leader'], FILTER_VALIDATE_BOOLEAN)
                : ! empty($data['leadership_position']);

            if ($isLeader && ! empty($data['leadership_position'])) {
                $position = trim((string) $data['leadership_position']);
                $from = ! empty($data['leadership_from']) ? (string) $data['leadership_from'] : $today;
                $to = ! empty($data['leadership_to']) ? (string) $data['leadership_to'] : null;

                if ($to !== null && $to < $from) {
                    throw new DomainException(
                        'INVALID_LEADERSHIP_PERIOD',
                        'Tanggal akhir menjabat tidak boleh sebelum tanggal mulai menjabat.'
                    );
                }

                $terminateTerms($position, array_key_exists('is_leader', $data));

                $existingTerm = $lecturer->leadershipTerms()
                    ->where('position', $position)
                    ->where(fn ($query) => $query->whereNull('valid_to')->orWhereDate('valid_to', '>=', $today))
                    ->orderByDesc('valid_from')
                    ->first();

                if ($existingTerm !== null) {
                    $existingTerm->update(['valid_from' => $from, 'valid_to' => $to]);
                } else {
                    $lecturer->leadershipTerms()->create([
                        'position' => $position,
                        'valid_from' => $from,
                        'valid_to' => $to,
                    ]);
                }

                $lecturer->unsetRelation('leadershipTerms');
                $this->audit->log('lecturer.leadership_updated', $lecturer, null, [
                    'position' => $position,
                    'valid_from' => $from,
                    'valid_to' => $to,
                ]);
            } elseif ($hasLeadershipInput) {
                $changed = $terminateTerms(null, array_key_exists('is_leader', $data));
                $lecturer->unsetRelation('leadershipTerms');

                if ($changed) {
                    $this->audit->log('lecturer.leadership_ended', $lecturer, null, ['ended_on' => $today]);
                }
            }

            $period = Period::query()->active()->first();

            $hasNonEmptySks = (($data['target_sks'] ?? null) !== null && $data['target_sks'] !== '')
                || (($data['max_sks'] ?? null) !== null && $data['max_sks'] !== '');

            if ($period === null && $hasNonEmptySks) {
                throw new DomainException('DATA_INCOMPLETE', 'Belum ada semester aktif untuk menyimpan target SKS.');
            }

            if ($period !== null && (array_key_exists('target_sks', $data) || array_key_exists('max_sks', $data))) {
                $lecturer->loadTargets()->updateOrCreate(
                    ['period_id' => $period->id],
                    ['target_sks' => $data['target_sks'] ?? null, 'max_sks' => $data['max_sks'] ?? null],
                );
            }

            if ($syncCourses) {
                $selectedIds = array_values(array_unique(array_map('intval', $data['course_ids'] ?? [])));
                $sourceIds = $period !== null
                    ? ($this->sourceCourseIdsByLecturer(collect([$lecturer]), $period, Course::query()->get(['id', 'name']))[$lecturer->id] ?? [])
                    : [];

                $previousManual = $lecturer->expertises()
                    ->where('field', LecturerExpertise::ADMIN_TEACHING)
                    ->whereNotNull('course_id')
                    ->pluck('course_id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->values()
                    ->all();
                $previousExcluded = $lecturer->expertises()
                    ->where('field', LecturerExpertise::ADMIN_EXCLUDED)
                    ->whereNotNull('course_id')
                    ->pluck('course_id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->values()
                    ->all();

                $toRemoveManual = array_values(array_diff($previousManual, $selectedIds));
                $toAddManual = array_values(array_diff($selectedIds, $previousManual, $sourceIds));
                $desiredExcluded = array_values(array_diff($sourceIds, $selectedIds));
                $toRemoveExcluded = array_values(array_diff($previousExcluded, $desiredExcluded));
                $toAddExcluded = array_values(array_diff($desiredExcluded, $previousExcluded));

                if ($toRemoveManual !== []) {
                    $lecturer->expertises()
                        ->where('field', LecturerExpertise::ADMIN_TEACHING)
                        ->whereIn('course_id', $toRemoveManual)
                        ->delete();
                }

                foreach ($toAddManual as $courseId) {
                    $lecturer->expertises()->create(['course_id' => $courseId, 'field' => LecturerExpertise::ADMIN_TEACHING]);
                }

                if ($toRemoveExcluded !== []) {
                    $lecturer->expertises()
                        ->where('field', LecturerExpertise::ADMIN_EXCLUDED)
                        ->whereIn('course_id', $toRemoveExcluded)
                        ->delete();
                }

                foreach ($toAddExcluded as $courseId) {
                    $lecturer->expertises()->create(['course_id' => $courseId, 'field' => LecturerExpertise::ADMIN_EXCLUDED]);
                }

                if ($toRemoveManual !== [] || $toAddManual !== [] || $toRemoveExcluded !== [] || $toAddExcluded !== []) {
                    $this->audit->log(
                        'lecturer.teaching_courses_updated',
                        $lecturer,
                        ['course_ids' => $previousManual, 'excluded_course_ids' => $previousExcluded],
                        ['course_ids' => array_values(array_diff(array_unique([...$previousManual, ...$toAddManual]), $toRemoveManual)), 'excluded_course_ids' => $desiredExcluded],
                    );
                }
            }

            $this->audit->log($before === null ? 'lecturer.created' : 'lecturer.updated', $lecturer, $before, $lecturer->only(self::AUDITED));

            return $lecturer;
        });
    }

    /**
     * Aksi massal Data Dosen dalam satu transaksi; setiap dosen yang berubah dicatat di audit log (B17).
     *
     * @param  list<int>  $lecturerIds
     * @param  array{target_sks?: float|int|string|null, max_sks?: float|int|string|null}  $data
     * @return int Jumlah dosen yang diproses
     */
    public function batchUpdate(array $lecturerIds, string $action, array $data): int
    {
        return DB::transaction(function () use ($lecturerIds, $action, $data): int {
            $lecturers = Lecturer::query()->whereIn('id', $lecturerIds)->lockForUpdate()->get();
            $period = $action === 'set_target_sks' ? Period::query()->active()->first() : null;

            if ($action === 'set_target_sks' && $period === null) {
                throw new DomainException('DATA_INCOMPLETE', 'Belum ada semester aktif untuk menyimpan target SKS.');
            }

            $affectedCount = 0;

            foreach ($lecturers as $lecturer) {
                if ($action === 'set_target_sks') {
                    $target = $lecturer->loadTargets()->firstOrNew(['period_id' => $period->id]);
                    $before = $target->exists ? $target->only(['target_sks', 'max_sks']) : null;
                    $target->fill(['target_sks' => $data['target_sks'] ?? null, 'max_sks' => $data['max_sks'] ?? null])->save();
                    $this->audit->log('lecturer.batch_set_target_sks', $lecturer, $before, $target->only(['target_sks', 'max_sks']) + ['period_id' => $period->id]);
                    $affectedCount++;

                    continue;
                }

                if ($action === 'remove_leadership') {
                    if ($this->endAllLeadershipTerms($lecturer, 'lecturer.batch_remove_leadership')) {
                        $affectedCount++;
                    }

                    continue;
                }

                $before = $lecturer->only(['profile_status', 'homebase']);
                $lecturer->forceFill(match ($action) {
                    'verify' => ['profile_status' => LecturerProfileStatus::Verified],
                    'unverify' => ['profile_status' => LecturerProfileStatus::Unverified],
                    'homebase_ptik' => ['homebase' => LecturerHomebase::Ptik],
                    'homebase_tekom' => ['homebase' => LecturerHomebase::Tekom],
                    'homebase_external' => ['homebase' => LecturerHomebase::External],
                })->save();
                $after = $lecturer->only(['profile_status', 'homebase']);
                $this->audit->log('lecturer.batch_'.$action, $lecturer, $before, $after);
                $affectedCount++;
            }

            return $affectedCount;
        });
    }

    /**
     * Akhiri/cabut status pimpinan aktif & terjadwal milik seorang dosen.
     */
    public function removeLeadership(Lecturer $lecturer): bool
    {
        return DB::transaction(fn (): bool => $this->endAllLeadershipTerms($lecturer, 'lecturer.leadership_ended'));
    }

    private function endAllLeadershipTerms(Lecturer $lecturer, string $auditAction): bool
    {
        $today = now()->toDateString();
        $yesterday = now()->subDay()->toDateString();

        $activeOrFuture = fn () => $lecturer->leadershipTerms()
            ->where(fn ($query) => $query->whereNull('valid_to')->orWhereDate('valid_to', '>=', $today));

        $ended = (clone $activeOrFuture())->whereDate('valid_from', '<', $today)->update(['valid_to' => $yesterday]);
        $deleted = (clone $activeOrFuture())->whereDate('valid_from', '>=', $today)->delete();
        $lecturer->unsetRelation('leadershipTerms');

        if (($ended + $deleted) > 0) {
            $this->audit->log($auditAction, $lecturer, null, ['ended_on' => $today, 'ended_count' => $ended, 'deleted_count' => $deleted]);

            return true;
        }

        return false;
    }

    /**
     * Edit massal langsung di tabel (Inline Grid).
     *
     * @param  list<array{id: int|string, name: string, nip?: string|null, nidn?: string|null, homebase?: string|null, profile_status: string, target_sks?: int|string|null, max_sks?: int|string|null}>  $items
     * @return int Jumlah dosen yang disimpan
     */
    public function bulkUpdate(array $items): int
    {
        return DB::transaction(function () use ($items): int {
            $period = Period::query()->active()->first();

            if ($period === null) {
                foreach ($items as $item) {
                    $hasNonEmptySks = (($item['target_sks'] ?? null) !== null && $item['target_sks'] !== '')
                        || (($item['max_sks'] ?? null) !== null && $item['max_sks'] !== '');
                    if ($hasNonEmptySks) {
                        throw new DomainException('DATA_INCOMPLETE', 'Belum ada semester aktif untuk menyimpan target SKS.');
                    }
                }
            }

            $updatedCount = 0;

            foreach ($items as $item) {
                $lecturer = Lecturer::query()->lockForUpdate()->find((int) $item['id']);
                if (! $lecturer) {
                    continue;
                }

                $before = $lecturer->only(['name', 'nip', 'nidn', 'homebase', 'profile_status']);
                $beforeTarget = $period
                    ? $lecturer->loadTargets()->where('period_id', $period->id)->first()?->only(['target_sks', 'max_sks'])
                    : null;

                $nip = trim((string) ($item['nip'] ?? '')) ?: null;
                $nidn = trim((string) ($item['nidn'] ?? '')) ?: null;
                $homebaseValue = trim((string) ($item['homebase'] ?? ''));

                $lecturer->forceFill([
                    'name' => Str::squish((string) $item['name']),
                    'nip' => $nip,
                    'nidn' => $nidn,
                    'homebase' => $homebaseValue !== '' ? LecturerHomebase::tryFrom($homebaseValue) : null,
                    'profile_status' => LecturerProfileStatus::from((string) $item['profile_status']),
                ])->save();

                $afterTarget = $beforeTarget;
                if ($period !== null && (array_key_exists('target_sks', $item) || array_key_exists('max_sks', $item))) {
                    $targetSks = is_numeric($item['target_sks'] ?? null) ? (int) $item['target_sks'] : null;
                    $maxSks = is_numeric($item['max_sks'] ?? null) ? (int) $item['max_sks'] : null;

                    $target = $lecturer->loadTargets()->firstOrNew(['period_id' => $period->id]);
                    $target->fill(['target_sks' => $targetSks, 'max_sks' => $maxSks])->save();
                    $afterTarget = $target->only(['target_sks', 'max_sks']);
                }

                $after = $lecturer->only(['name', 'nip', 'nidn', 'homebase', 'profile_status']);
                if ($before !== $after || $beforeTarget !== $afterTarget) {
                    $this->audit->log(
                        'lecturer.bulk_updated',
                        $lecturer,
                        $before + ['target' => $beforeTarget],
                        $after + ['target' => $afterTarget],
                    );
                }

                $updatedCount++;
            }

            return $updatedCount;
        });
    }

    /**
     * @param  Collection<int, Lecturer>  $lecturers
     * @param  list<int>  $periodIds
     * @return array<int, array<string, list<int>>>
     */
    public function rosterInstructorIds(Collection $lecturers, array $periodIds, bool $lock = false): array
    {
        $importsByFile = Import::query()
            ->whereIn('period_id', $periodIds)
            ->where('status', ImportStatus::Committed)
            ->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get(['period_id', 'original_name'])
            ->groupBy('original_name');
        $instructors = [];

        foreach ($lecturers as $lecturer) {
            foreach ($lecturer->source_data['rosters'] ?? [] as $file => $record) {
                $imports = $importsByFile->get($file);
                $courses = $record['raw']['MATA KULIAH YANG DIAMPU (SESUAI JADWAL)'] ?? null;
                if ($imports === null || ! is_string($courses)) {
                    continue;
                }

                foreach (preg_split('/\R/u', $courses) ?: [] as $line) {
                    $courseName = Str::lower(Str::squish(preg_replace('/^\s*[-•]\s*/u', '', $line) ?? ''));
                    if ($courseName === '') {
                        continue;
                    }

                    foreach ($imports as $import) {
                        $instructors[$import->period_id][$courseName][] = $lecturer->id;
                    }
                }
            }
        }

        return $instructors;
    }

    /**
     * Mata kuliah yang tercatat otomatis pada periode aktif (penugasan mengajar & roster jadwal).
     *
     * @param  Collection<int, Lecturer>  $lecturers
     * @param  Collection<int, Course>  $courses
     * @return array<int, list<int>>
     */
    public function sourceCourseIdsByLecturer(Collection $lecturers, ?Period $period, Collection $courses): array
    {
        if ($period === null || $lecturers->isEmpty() || $courses->isEmpty()) {
            return [];
        }

        $courseIds = $courses->pluck('id')->all();
        $sourceCourses = [];

        $scheduled = TeachingAssignment::query()
            ->join('course_offerings', 'course_offerings.id', '=', 'teaching_assignments.course_offering_id')
            ->where('course_offerings.period_id', $period->id)
            ->whereIn('teaching_assignments.lecturer_id', $lecturers->pluck('id'))
            ->distinct()
            ->get(['teaching_assignments.lecturer_id', 'course_offerings.course_id']);
        foreach ($scheduled as $assignment) {
            $sourceCourses[(int) $assignment->lecturer_id][] = (int) $assignment->course_id;
        }

        $offeredIds = CourseOffering::query()->whereBelongsTo($period)->distinct()->pluck('course_id')->flip();
        $roster = $this->rosterInstructorIds($lecturers, [$period->id]);
        foreach ($courses as $course) {
            if (! $offeredIds->has($course->id)) {
                continue;
            }

            $name = Str::lower(Str::squish($course->name));
            foreach ($roster[$period->id][$name] ?? [] as $lecturerId) {
                $sourceCourses[(int) $lecturerId][] = (int) $course->id;
            }
        }

        return collect($sourceCourses)->map(
            static fn (array $ids): array => array_values(array_unique(array_intersect($ids, $courseIds)))
        )->all();
    }

    /**
     * @param  Collection<int, CourseOffering>  $offerings
     * @param  Collection<int, Lecturer>  $lecturers
     * @return array<int, list<int>>
     */
    public function instructorIdsByOffering(Collection $offerings, Collection $lecturers, bool $lock = false): array
    {
        $courseIds = $offerings->pluck('course_id')->unique();
        $manual = LecturerExpertise::query()->where('field', LecturerExpertise::ADMIN_TEACHING)
            ->whereIn('course_id', $courseIds)->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get(['course_id', 'lecturer_id'])->groupBy('course_id');
        $excluded = LecturerExpertise::query()->where('field', LecturerExpertise::ADMIN_EXCLUDED)
            ->whereIn('course_id', $courseIds)->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get(['course_id', 'lecturer_id'])->groupBy('course_id');
        $rosters = $this->rosterInstructorIds($lecturers, $offerings->pluck('period_id')->unique()->all(), $lock);
        $current = TeachingAssignment::query()
            ->join('course_offerings', 'course_offerings.id', '=', 'teaching_assignments.course_offering_id')
            ->whereIn('course_offerings.course_id', $courseIds)
            ->whereIn('course_offerings.period_id', $offerings->pluck('period_id')->unique())
            ->select('course_offerings.period_id', 'course_offerings.course_id', 'teaching_assignments.lecturer_id')
            ->distinct()->get()
            ->groupBy(fn (TeachingAssignment $assignment): string => $assignment->period_id.':'.$assignment->course_id);

        return $offerings->mapWithKeys(function (CourseOffering $offering) use ($current, $excluded, $manual, $rosters): array {
            $name = Str::lower(Str::squish($offering->course?->name ?? ''));
            $excludedIds = $excluded->get($offering->course_id, collect())->pluck('lecturer_id');
            $ids = $current->get($offering->period_id.':'.$offering->course_id, collect())->pluck('lecturer_id')
                ->merge($manual->get($offering->course_id, collect())->pluck('lecturer_id'))
                ->merge($rosters[$offering->period_id][$name] ?? [])
                ->diff($excludedIds);

            return [$offering->id => $ids->unique()->sort()->values()->all()];
        })->all();
    }

    /**
     * Impor kolom Nama, NIP, NIDN, Homebase (JTIK/Luar), Pangkat, Gol., Jabatan dari Excel/CSV.
     * Baris dicocokkan lewat NIP, lalu NIDN, lalu nama. Dosen dengan NIP atau NIDN dianggap terverifikasi.
     *
     * @return array{created: int, updated: int}
     *
     * @throws DomainException LECTURER_IMPORT_INVALID|LECTURER_IMPORT_HEADER_MISSING|LECTURER_IMPORT_CONFLICT
     */
    public function import(UploadedFile $file): array
    {
        $path = (string) $file->getRealPath();
        $extension = strtolower($file->getClientOriginalExtension());

        if ($path === '') {
            throw new DomainException(
                'LECTURER_IMPORT_INVALID',
                'Berkas spreadsheet tidak dapat dibaca. Pastikan berkas diunggah dengan benar.'
            );
        }

        try {
            $readerType = match ($extension) {
                'csv', 'txt' => 'Csv',
                'xls' => 'Xls',
                'xlsx' => 'Xlsx',
                default => null,
            };

            $reader = $readerType !== null
                ? IOFactory::createReader($readerType)
                : IOFactory::createReaderForFile($path);

            $spreadsheet = $reader->load($path);
            $rows = $spreadsheet->getActiveSheet()->toArray(null, true, false, false);
            $spreadsheet->disconnectWorksheets();
        } catch (ReaderException|Throwable) {
            throw new DomainException(
                'LECTURER_IMPORT_INVALID',
                'Berkas spreadsheet tidak dapat dibaca. Pastikan format berkas adalah .xlsx, .xls, atau .csv yang valid.'
            );
        }

        $header = array_map(fn ($cell): string => Str::lower(Str::squish((string) $cell)), array_shift($rows) ?? []);
        $column = function (string ...$names) use ($header): ?int {
            foreach ($names as $name) {
                if (($index = array_search($name, $header, true)) !== false) {
                    return $index;
                }
            }

            return null;
        };

        $columns = [
            'name' => $column('nama'),
            'nip' => $column('nip'),
            'nidn' => $column('nidn'),
            'homebase' => $column('homebase', 'asal'),
            'rank' => $column('pangkat'),
            'grade' => $column('gol.', 'gol', 'golongan'),
            'functional_position' => $column('jabatan', 'jabatan fungsional'),
        ];

        $result = ['created' => 0, 'updated' => 0];

        if ($columns['name'] === null) {
            throw new DomainException(
                'LECTURER_IMPORT_HEADER_MISSING',
                'Kolom wajib "Nama" tidak ditemukan pada baris header berkas.'
            );
        }

        DB::transaction(function () use ($rows, $columns, &$result): void {
            foreach ($rows as $index => $cells) {
                $rowNumber = $index + 2;
                $value = fn (string $key): ?string => $columns[$key] === null ? null : (Str::squish((string) ($cells[$columns[$key]] ?? '')) ?: null);
                $name = $value('name');

                if ($name === null) {
                    continue;
                }

                $rawNip = $value('nip');
                $nip = null;
                if ($rawNip !== null) {
                    $cleanNip = preg_replace('/[\s\-]+/', '', $rawNip) ?? '';
                    if (preg_match('/[eE]/', $rawNip) === 1 || preg_match('/^\d{18}$/', $cleanNip) !== 1) {
                        throw new DomainException(
                            'LECTURER_IMPORT_INVALID_NIP',
                            "NIP dosen \"{$name}\" (baris {$rowNumber}) harus terdiri atas 18 angka (ditemukan: \"{$rawNip}\"). Pastikan kolom NIP di spreadsheet berformat Teks.",
                            ['row' => $rowNumber, 'name' => $name],
                        );
                    }
                    $nip = $cleanNip;
                }

                $nidn = $value('nidn');
                if ($nidn !== null && mb_strlen($nidn) > 20) {
                    throw new DomainException(
                        'LECTURER_IMPORT_INVALID_NIDN',
                        "NIDN dosen \"{$name}\" (baris {$rowNumber}) melebihi batas maksimal 20 karakter.",
                        ['row' => $rowNumber, 'name' => $name],
                    );
                }
                $homebaseText = Str::lower((string) $value('homebase'));
                $homebase = match (true) {
                    Str::contains($homebaseText, ['luar', 'eksternal', 'external']) => LecturerHomebase::External,
                    Str::contains($homebaseText, ['tekom', 'teknik komputer']) => LecturerHomebase::Tekom,
                    Str::contains($homebaseText, ['ptik', 'pendidikan teknik informatika']) => LecturerHomebase::Ptik,
                    default => null,
                };
                $position = $value('functional_position');

                $lecturer = match (true) {
                    $nip !== null && ($found = Lecturer::query()->withTrashed()->where('nip', $nip)->first()) !== null => $found,
                    $nidn !== null && ($found = Lecturer::query()->withTrashed()->where('nidn', $nidn)->first()) !== null => $found,
                    default => Lecturer::query()
                        ->withTrashed()
                        ->where(fn ($query) => $query->where('name', $name)->orWhere('source_name', $name))
                        ->orderByRaw('CASE WHEN deleted_at IS NULL THEN 0 ELSE 1 END')
                        ->first(),
                };

                $attributes = array_filter([
                    'nip' => $nip,
                    'nidn' => $nidn,
                    'homebase' => $homebase,
                    'rank' => $value('rank'),
                    'grade' => $value('grade'),
                    'functional_position' => $position !== null && Str::upper($position) === 'BELUM' ? 'Belum ada' : $position,
                    'profile_status' => ($nip ?? $nidn) !== null ? LecturerProfileStatus::Verified : null,
                ], fn ($attribute): bool => $attribute !== null);

                try {
                    if ($lecturer === null) {
                        Lecturer::create([
                            'name' => $name,
                            ...$attributes,
                            'profile_status' => $attributes['profile_status'] ?? LecturerProfileStatus::Unverified,
                            'is_active' => true,
                        ]);
                        $result['created']++;
                    } else {
                        if ($lecturer->trashed()) {
                            $lecturer->restore();
                        }

                        // Nama dari jadwal dipertahankan bila baris cocok lewat NIP/NIDN.
                        $lecturer->update($nip !== null || $nidn !== null ? $attributes : ['name' => $name, ...$attributes]);
                        $result['updated']++;
                    }
                } catch (QueryException $exception) {
                    $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
                    $errorMessage = Str::lower($exception->getMessage());
                    $isUniqueConflict = str_starts_with($sqlState, '23')
                        || str_contains($errorMessage, 'unique')
                        || str_contains($errorMessage, 'duplicate');

                    if ($isUniqueConflict) {
                        throw new DomainException(
                            'LECTURER_IMPORT_CONFLICT',
                            "Data dosen \"{$name}\" (baris {$rowNumber}) bentrok dengan NIP atau NIDN yang sudah terdaftar pada dosen lain.",
                            ['row' => $rowNumber, 'name' => $name],
                        );
                    }

                    throw new DomainException(
                        'LECTURER_IMPORT_FAILED',
                        "Data dosen \"{$name}\" (baris {$rowNumber}) gagal disimpan karena format atau panjang data melebihi batas kolom.",
                        ['row' => $rowNumber, 'name' => $name],
                    );
                }
            }
        });

        return $result;
    }
}
