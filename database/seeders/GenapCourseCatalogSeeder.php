<?php

namespace Database\Seeders;

use App\Models\Academic\Course;
use Illuminate\Database\Seeder;

/**
 * Menambahkan master mata kuliah semester genap (Smt 2, 4, 6 & kurikulum lama) dari jadwal TA Genap JTIK 2025/2026
 * serta memperbaiki jalur konsentrasi/pilihan untuk mata kuliah Smt 6 yang sebelumnya hanya muncul sebagai kelas mengulang.
 */
class GenapCourseCatalogSeeder extends Seeder
{
    public static function path(): string
    {
        return database_path('data/mata-kuliah-genap-2025-2026.csv');
    }

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $path = self::path();
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return;
        }

        try {
            $firstLine = fgets($handle);
            if ($firstLine === false) {
                return;
            }

            $firstLine = preg_replace('/^\xEF\xBB\xBF/', '', $firstLine) ?? $firstLine;
            $headers = str_getcsv(trim($firstLine));
            $headers = array_map(static fn (?string $header): string => trim((string) $header), $headers);

            while (($row = fgetcsv($handle)) !== false) {
                if ($row === [null] || count($row) < count($headers)) {
                    continue;
                }

                $record = array_combine($headers, array_slice($row, 0, count($headers)));
                if ($record === false) {
                    continue;
                }

                $code = strtoupper(trim((string) ($record['code'] ?? '')));
                if ($code === '') {
                    continue;
                }

                $name = trim((string) ($record['name'] ?? ''));
                $sks = (int) trim((string) ($record['sks'] ?? '0'));
                $curriculum = trim((string) ($record['curriculum'] ?? ''));
                $studyProgram = trim((string) ($record['study_program'] ?? ''));
                $semester = (int) trim((string) ($record['semester'] ?? '0'));
                $track = trim((string) ($record['track'] ?? ''));

                $curriculumValue = $curriculum !== '' ? $curriculum : null;
                $studyProgramValue = $studyProgram !== '' ? $studyProgram : null;
                $semesterValue = $semester > 0 ? $semester : null;
                $trackValue = $track !== '' ? $track : null;

                $existing = Course::withTrashed()->where('code', $code)->first();

                if ($existing === null) {
                    Course::query()->create([
                        'code' => $code,
                        'name' => $name,
                        'sks' => $sks,
                        'curriculum' => $curriculumValue,
                        'study_program' => $studyProgramValue,
                        'semester' => $semesterValue,
                        'track' => $trackValue,
                    ]);

                    continue;
                }

                $updates = [];

                if ($existing->curriculum === null && $curriculumValue !== null) {
                    $updates['curriculum'] = $curriculumValue;
                }

                if ($existing->study_program === null && $studyProgramValue !== null) {
                    $updates['study_program'] = $studyProgramValue;
                }

                if ($existing->semester === null && $semesterValue !== null) {
                    $updates['semester'] = $semesterValue;
                }

                if ($trackValue !== null && ($existing->track === null || ($existing->track === 'regular' && $trackValue !== 'regular'))) {
                    $updates['track'] = $trackValue;
                }

                if ($updates !== []) {
                    $existing->forceFill($updates)->save();
                }
            }
        } finally {
            fclose($handle);
        }

        self::pruneLegacyCourses();
    }

    /**
     * Arsipkan mata kuliah kurikulum lama (2014, 2018, Smt 1 Kur. 2021) yang terikat data Ganjil dan hapus sisanya.
     */
    public static function pruneLegacyCourses(): void
    {
        $ganjilSourceCodes = ScheduleSourceData::rows()
            ->pluck('course_code')
            ->map(static fn (string $code): string => strtoupper(trim($code)))
            ->unique()
            ->all();

        $legacyCourses = Course::withTrashed()
            ->where(static function ($query): void {
                $query->whereIn('curriculum', ['2014', '2018'])
                    ->orWhere(static function ($subQuery): void {
                        $subQuery->where('curriculum', '2021')
                            ->where('semester', 1);
                    });
            })
            ->get();

        foreach ($legacyCourses as $course) {
            $hasReferences = $course->offerings()->exists()
                || $course->expertises()->exists()
                || in_array(strtoupper(trim($course->code)), $ganjilSourceCodes, true);

            if ($hasReferences) {
                if (! $course->trashed()) {
                    $course->delete();
                }

                continue;
            }

            $course->forceDelete();
        }
    }
}
