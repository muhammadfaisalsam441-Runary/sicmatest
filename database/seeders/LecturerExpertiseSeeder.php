<?php

namespace Database\Seeders;

use App\Enums\LecturerProfileStatus;
use App\Models\Academic\Course;
use App\Models\Lecturer\Lecturer;
use App\Models\Lecturer\LecturerExpertise;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Mengisi daftar permanen mata kuliah diampu setiap dosen (`lecturer_expertises`)
 * berdasarkan jadwal resmi JTIK Semester Ganjil 2026/2027 dan Genap 2025/2026,
 * sekaligus menambahkan dosen yang baru muncul pada jadwal Genap.
 */
class LecturerExpertiseSeeder extends Seeder
{
    public static function path(): string
    {
        return database_path('data/keahlian-dosen-jtik.csv');
    }

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $path = self::path();
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new RuntimeException('Berkas keahlian dosen tidak ditemukan: '.$path);
        }

        $coursesByCode = Course::query()
            ->get(['id', 'code'])
            ->keyBy(static fn (Course $course): string => strtoupper(trim((string) $course->code)));

        $lecturers = Lecturer::withTrashed()->get();
        $lecturersByExact = [];
        $lecturersByFolded = [];

        $registerLecturer = static function (Lecturer $lecturer) use (&$lecturersByExact, &$lecturersByFolded): void {
            $exact = Str::squish($lecturer->name);
            $lecturersByExact[$exact] = $lecturer;
            $lecturersByFolded[Str::lower($exact)] = $lecturer;

            if ($lecturer->source_name !== null && trim($lecturer->source_name) !== '') {
                $sourceExact = Str::squish($lecturer->source_name);
                $lecturersByExact[$sourceExact] ??= $lecturer;
                $lecturersByFolded[Str::lower($sourceExact)] ??= $lecturer;
            }
        };

        foreach ($lecturers as $existingLecturer) {
            $registerLecturer($existingLecturer);
        }

        try {
            $firstLine = fgets($handle);
            if ($firstLine === false) {
                return;
            }

            $firstLine = preg_replace('/^\xEF\xBB\xBF/', '', $firstLine) ?? $firstLine;
            $headers = array_map(
                static fn (?string $header): string => trim((string) $header),
                str_getcsv(trim($firstLine), escape: ''),
            );

            $excludedByLecturer = [];
            $now = now();

            while (($row = fgetcsv($handle, escape: '')) !== false) {
                if ($row === [null] || count($row) < count($headers)) {
                    continue;
                }

                $record = array_combine($headers, array_slice($row, 0, count($headers)));
                if ($record === false) {
                    continue;
                }

                $lecturerName = Str::squish((string) ($record['lecturer_name'] ?? ''));
                $courseCode = strtoupper(trim((string) ($record['course_code'] ?? '')));

                if ($lecturerName === '' || $courseCode === '') {
                    continue;
                }

                $course = $coursesByCode->get($courseCode);
                if ($course === null) {
                    continue;
                }

                $lecturer = $lecturersByExact[$lecturerName]
                    ?? $lecturersByFolded[Str::lower($lecturerName)]
                    ?? null;

                if ($lecturer === null) {
                    $lecturer = Lecturer::query()->create([
                        'name' => $lecturerName,
                        'nidn' => null,
                        'homebase' => null,
                        'profile_status' => LecturerProfileStatus::Verified,
                        'is_active' => true,
                        'source_name' => $lecturerName,
                    ]);
                    $registerLecturer($lecturer);
                } elseif ($lecturer->trashed()) {
                    $lecturer->restore();
                }

                if (! isset($excludedByLecturer[$lecturer->id])) {
                    $excludedByLecturer[$lecturer->id] = LecturerExpertise::query()
                        ->where('lecturer_id', $lecturer->id)
                        ->where('field', LecturerExpertise::ADMIN_EXCLUDED)
                        ->whereNotNull('course_id')
                        ->pluck('course_id')
                        ->flip()
                        ->all();
                }

                if (isset($excludedByLecturer[$lecturer->id][$course->id])) {
                    continue;
                }

                LecturerExpertise::query()->firstOrCreate(
                    [
                        'lecturer_id' => $lecturer->id,
                        'course_id' => $course->id,
                        'field' => LecturerExpertise::ADMIN_TEACHING,
                    ],
                    [
                        'verified_at' => $now,
                    ],
                );
            }
        } finally {
            fclose($handle);
        }
    }
}
