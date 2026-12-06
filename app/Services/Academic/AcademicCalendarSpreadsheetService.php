<?php

namespace App\Services\Academic;

use App\Enums\CalendarExceptionType;
use App\Enums\ScheduleVersionStatus;
use App\Models\Academic\CalendarException;
use App\Models\Academic\Period;
use App\Services\Scheduling\ScheduleBlockBuilder;
use App\Services\Scheduling\ScheduleExportService;
use App\Support\AvailabilityCache;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Layanan ekspor, unduh templat, dan impor kalender akademik serta hari libur berbasis Excel (.xlsx/.csv).
 */
class AcademicCalendarSpreadsheetService
{
    private const int MAX_EXCEPTION_RANGE_DAYS = 90;

    public function __construct(
        private ScheduleBlockBuilder $blockBuilder,
    ) {}

    /**
     * Ekspor data periode dan hari libur ke berkas Excel (.xlsx) 2 sheet.
     */
    public function export(?Period $onlyPeriod = null): StreamedResponse
    {
        $periods = $onlyPeriod !== null
            ? collect([$onlyPeriod->load(['calendarExceptions' => fn ($q) => $q->orderBy('date')])])
            : Period::query()
                ->with(['calendarExceptions' => fn ($q) => $q->orderBy('date')])
                ->orderByDesc('start_date')
                ->orderByDesc('id')
                ->get();

        $spreadsheet = new Spreadsheet;
        $spreadsheet->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);

        $periodSheet = $spreadsheet->getActiveSheet();
        $periodSheet->setTitle('Kalender Semester');

        $periodRows = $periods->map(fn (Period $period): array => [
            $period->name,
            $period->start_date?->toDateString() ?? '',
            $period->end_date?->toDateString() ?? '',
            $period->uts_start?->toDateString() ?? '',
            $period->uts_end?->toDateString() ?? '',
            $period->uas_start?->toDateString() ?? '',
            $period->uas_end?->toDateString() ?? '',
            $period->is_active ? 'Aktif' : 'Tersimpan',
        ])->values()->all();

        $this->populateTableSheet(
            $periodSheet,
            ['Nama Semester', 'Mulai Kuliah', 'Akhir Kuliah', 'Mulai UTS', 'Selesai UTS', 'Mulai UAS', 'Selesai UAS', 'Status'],
            $periodRows,
        );

        $holidaySheet = $spreadsheet->createSheet();
        $holidaySheet->setTitle('Hari Libur');

        $holidayRows = [];
        foreach ($periods as $period) {
            foreach ($period->calendarExceptions as $exception) {
                $holidayRows[] = [
                    $period->name,
                    $exception->date?->toDateString() ?? '',
                    $exception->type->label(),
                    $exception->note ?? '',
                ];
            }
        }

        $this->populateTableSheet(
            $holidaySheet,
            ['Nama Semester', 'Tanggal', 'Jenis', 'Keterangan'],
            $holidayRows,
        );

        $spreadsheet->setActiveSheetIndex(0);

        $slug = $onlyPeriod !== null ? Str::slug($onlyPeriod->name) : 'semua-semester';
        $filename = "kalender-akademik-{$slug}-".now()->toDateString().'.xlsx';

        return $this->streamSpreadsheet($spreadsheet, $filename);
    }

    /**
     * Unduh templat Excel (.xlsx) 3 sheet siap isi untuk impor kalender & hari libur.
     */
    public function template(?Period $activePeriod = null): StreamedResponse
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);

        $examplePeriod = $activePeriod?->name ?? 'Ganjil '.now()->year.'/'.(now()->year + 1);
        $next = $activePeriod?->nextTermSuggestion() ?? [
            'name' => 'Genap '.now()->year.'/'.(now()->year + 1),
            'start_date' => now()->addMonths(5)->startOfMonth()->toDateString(),
            'end_date' => now()->addMonths(9)->endOfMonth()->toDateString(),
        ];

        $periodSheet = $spreadsheet->getActiveSheet();
        $periodSheet->setTitle('Kalender Semester');
        $this->populateTableSheet(
            $periodSheet,
            ['Nama Semester', 'Mulai Kuliah', 'Akhir Kuliah', 'Mulai UTS', 'Selesai UTS', 'Mulai UAS', 'Selesai UAS', 'Status'],
            [
                [
                    $examplePeriod,
                    $activePeriod?->start_date?->toDateString() ?? now()->startOfMonth()->toDateString(),
                    $activePeriod?->end_date?->toDateString() ?? now()->addMonths(4)->endOfMonth()->toDateString(),
                    $activePeriod?->uts_start?->toDateString() ?? '',
                    $activePeriod?->uts_end?->toDateString() ?? '',
                    $activePeriod?->uas_start?->toDateString() ?? '',
                    $activePeriod?->uas_end?->toDateString() ?? '',
                    'Aktif',
                ],
                [
                    $next['name'],
                    $next['start_date'],
                    $next['end_date'],
                    '',
                    '',
                    '',
                    '',
                    'Tersimpan',
                ],
            ],
        );

        $holidaySheet = $spreadsheet->createSheet();
        $holidaySheet->setTitle('Hari Libur');
        $this->populateTableSheet(
            $holidaySheet,
            ['Nama Semester', 'Tanggal', 'Sampai Tanggal (Opsional)', 'Jenis', 'Keterangan'],
            [
                [$examplePeriod, '2026-12-25', '', 'Hari libur', 'Hari Raya Natal'],
                [$examplePeriod, '2026-12-24', '2026-12-24', 'Tidak ada perkuliahan', 'Cuti bersama'],
            ],
        );

        $guideSheet = $spreadsheet->createSheet();
        $guideSheet->setTitle('Panduan');
        $this->populateTableSheet(
            $guideSheet,
            ['Bagian', 'Petunjuk Pengisian'],
            [
                ['Format Tanggal', 'Gunakan format YYYY-MM-DD (misal: 2026-12-25), DD/MM/YYYY (25/12/2026), atau format tanggal bawaan Excel.'],
                ['Sheet Kalender Semester', 'Jika Nama Semester sudah ada di database, tanggalnya akan diperbarui. Jika belum ada, semester baru akan dibuat (tersimpan non-aktif).'],
                ['Sheet Hari Libur', 'Kolom Nama Semester boleh dikosongkan jika ingin otomatis masuk ke semester yang sedang aktif. Kolom Sampai Tanggal (Opsional) mendukung impor rentang hari sekaligus.'],
                ['Nilai Kolom Jenis', 'Isi "Hari libur" (atau "holiday") untuk hari libur nasional/fakultas, atau "Tidak ada perkuliahan" (atau "no_class") untuk tanggal tanpa kuliah.'],
                ['Impor CSV / 1 Sheet', 'Anda juga dapat mengunggah berkas Excel 1 sheet atau CSV berisi kolom Tanggal, Jenis, Keterangan untuk ditambahkan ke semester aktif.'],
            ],
        );

        $spreadsheet->setActiveSheetIndex(0);

        return $this->streamSpreadsheet($spreadsheet, 'template-kalender-akademik-sicma.xlsx');
    }

    /**
     * Impor kalender semester dan/atau daftar hari libur dari berkas Excel (.xlsx/.xls) atau CSV.
     *
     * @return array{
     *     periods_created: int,
     *     periods_updated: int,
     *     exceptions_created: int,
     *     exceptions_updated: int,
     *     skipped: int,
     *     affected_period_ids: list<int>,
     *     errors: list<string>
     * }
     */
    public function import(UploadedFile $file, ?Period $activePeriod = null): array
    {
        try {
            $realPath = $file->getRealPath();
            if (! is_string($realPath) || $realPath === '') {
                throw new \RuntimeException('Path berkas unggahan tidak valid.');
            }
            $spreadsheet = IOFactory::load($realPath);
        } catch (Throwable) {
            return [
                'periods_created' => 0,
                'periods_updated' => 0,
                'exceptions_created' => 0,
                'exceptions_updated' => 0,
                'skipped' => 0,
                'affected_period_ids' => [],
                'errors' => ['Berkas tidak dapat dibaca. Pastikan format Excel/CSV valid dan tidak rusak.'],
            ];
        }

        $periodWorksheet = null;
        $holidayWorksheet = null;

        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $title = Str::lower(trim($sheet->getTitle()));
            $headers = $this->readNormalizedHeaders($sheet);

            if ($periodWorksheet === null && (str_contains($title, 'kalender') || str_contains($title, 'semester') || $this->looksLikePeriodHeaders($headers))) {
                $periodWorksheet = $sheet;

                continue;
            }

            if ($holidayWorksheet === null && (str_contains($title, 'libur') || str_contains($title, 'holiday') || $this->looksLikeHolidayHeaders($headers))) {
                $holidayWorksheet = $sheet;
            }
        }

        $periodsCreated = 0;
        $periodsUpdated = 0;
        $exceptionsCreated = 0;
        $exceptionsUpdated = 0;
        $skipped = 0;
        $affectedPeriodIds = [];
        $errors = [];

        DB::transaction(function () use (
            $periodWorksheet,
            $holidayWorksheet,
            $activePeriod,
            &$periodsCreated,
            &$periodsUpdated,
            &$exceptionsCreated,
            &$exceptionsUpdated,
            &$skipped,
            &$affectedPeriodIds,
            &$errors,
        ): void {
            $fallbackSlots = $activePeriod?->timeSlots()
                ->orderBy('start_minute')
                ->get()
                ->map(fn ($slot): array => [
                    'label' => $slot->label,
                    'start_minute' => $slot->start_minute,
                    'end_minute' => $slot->end_minute,
                ])
                ->values()
                ->all() ?: ScheduleExportService::DEFAULT_SLOTS;

            $periodsByLowerName = Period::query()->get()->keyBy(fn (Period $p): string => Str::lower(Str::squish($p->name)));
            $hasAnyActivePeriod = Period::query()->where('is_active', true)->exists();

            if ($periodWorksheet !== null) {
                $rows = $this->readTableRows($periodWorksheet);
                foreach ($rows as $rowIndex => $row) {
                    $lineNo = $rowIndex + 2;
                    $name = trim((string) $this->pickColumn($row, ['nama_semester', 'semester', 'name', 'periode']));
                    if ($name === '') {
                        continue;
                    }

                    $startDate = $this->parseDate($this->pickColumn($row, ['mulai_kuliah', 'start_date', 'mulai']));
                    $endDate = $this->parseDate($this->pickColumn($row, ['akhir_kuliah', 'end_date', 'akhir', 'selesai']));

                    if ($startDate === null || $endDate === null || $endDate->lessThanOrEqualTo($startDate)) {
                        $errors[] = "Sheet Kalender baris {$lineNo} ({$name}): tanggal mulai/akhir kuliah tidak valid.";
                        $skipped++;

                        continue;
                    }

                    $rawUtsStart = $this->pickColumn($row, ['mulai_uts', 'uts_start']);
                    $rawUtsEnd = $this->pickColumn($row, ['selesai_uts', 'uts_end']);
                    $rawUasStart = $this->pickColumn($row, ['mulai_uas', 'uas_start']);
                    $rawUasEnd = $this->pickColumn($row, ['selesai_uas', 'uas_end']);

                    [$utsStartStr, $utsEndStr] = $this->resolveExamRange(
                        $rawUtsStart,
                        $rawUtsEnd,
                        $startDate,
                        $endDate,
                        "Sheet Kalender baris {$lineNo} ({$name}): tanggal UTS",
                        $errors,
                    );
                    [$uasStartStr, $uasEndStr] = $this->resolveExamRange(
                        $rawUasStart,
                        $rawUasEnd,
                        $startDate,
                        $endDate,
                        "Sheet Kalender baris {$lineNo} ({$name}): tanggal UAS",
                        $errors,
                    );

                    $payload = [
                        'name' => $name,
                        'start_date' => $startDate->toDateString(),
                        'end_date' => $endDate->toDateString(),
                        'uts_start' => $utsStartStr,
                        'uts_end' => $utsEndStr,
                        'uas_start' => $uasStartStr,
                        'uas_end' => $uasEndStr,
                    ];

                    $lookupKey = Str::lower(Str::squish($name));
                    $existing = $periodsByLowerName->get($lookupKey);

                    if ($existing !== null) {
                        $existing->update($payload);
                        $alignedEffectiveFrom = now()->startOfDay()->max($startDate)->min($endDate)->toDateString();
                        $existing->scheduleVersions()
                            ->whereIn('status', [ScheduleVersionStatus::Draft, ScheduleVersionStatus::Ready])
                            ->where(fn ($query) => $query
                                ->whereDate('effective_from', '<', $startDate->toDateString())
                                ->orWhereDate('effective_from', '>', $endDate->toDateString()))
                            ->update(['effective_from' => $alignedEffectiveFrom]);
                        $periodsUpdated++;
                        $affectedPeriodIds[$existing->id] = true;
                    } else {
                        $created = Period::create([
                            ...$payload,
                            'timezone' => 'Asia/Makassar',
                            'is_active' => ! $hasAnyActivePeriod,
                        ]);
                        $hasAnyActivePeriod = true;

                        foreach ($fallbackSlots as $slot) {
                            $created->timeSlots()->create($slot);
                        }

                        $created->copyLoadTargetsFrom($activePeriod);

                        $periodsByLowerName->put($lookupKey, $created);
                        $periodsCreated++;
                        $affectedPeriodIds[$created->id] = true;
                    }
                }
            }

            if ($holidayWorksheet !== null) {
                $rows = $this->readTableRows($holidayWorksheet);
                $defaultTargetPeriod = $activePeriod ?? $periodsByLowerName->first();

                foreach ($rows as $rowIndex => $row) {
                    $lineNo = $rowIndex + 2;
                    $rawPeriodName = trim((string) $this->pickColumn($row, ['nama_semester', 'semester', 'periode', 'period']));
                    $rawDate = $this->pickColumn($row, ['tanggal', 'date', 'mulai']);

                    if ($rawPeriodName === '' && ($rawDate === null || trim((string) $rawDate) === '')) {
                        continue;
                    }

                    $targetPeriod = $rawPeriodName !== ''
                        ? ($periodsByLowerName->get(Str::lower(Str::squish($rawPeriodName))) ?? null)
                        : $defaultTargetPeriod;

                    if ($targetPeriod === null) {
                        $errors[] = "Sheet Hari Libur baris {$lineNo}: semester \"{$rawPeriodName}\" belum ditemukan.";
                        $skipped++;

                        continue;
                    }

                    $startDate = $this->parseDate($rawDate);
                    if ($startDate === null) {
                        $errors[] = "Sheet Hari Libur baris {$lineNo}: format tanggal tidak valid.";
                        $skipped++;

                        continue;
                    }

                    $untilRaw = $this->pickColumn($row, ['sampai_tanggal_opsional', 'sampai_tanggal', 'sampai', 'until']);
                    $untilDate = $this->parseDate($untilRaw) ?? $startDate;
                    if ($untilDate->lessThan($startDate)) {
                        $untilDate = $startDate;
                    }

                    if ($startDate->diffInDays($untilDate) > self::MAX_EXCEPTION_RANGE_DAYS) {
                        $errors[] = "Sheet Hari Libur baris {$lineNo}: rentang tanggal melebihi batas maksimal ".self::MAX_EXCEPTION_RANGE_DAYS.' hari.';
                        $skipped++;

                        continue;
                    }

                    $type = $this->parseExceptionType((string) $this->pickColumn($row, ['jenis', 'type']));
                    $note = trim((string) $this->pickColumn($row, ['keterangan', 'note', 'catatan']));
                    $noteValue = $note !== '' ? Str::limit($note, 120, '') : null;

                    foreach (CarbonPeriod::create($startDate->toDateString(), $untilDate->toDateString()) as $day) {
                        $dateString = $day->toDateString();
                        $existingException = CalendarException::query()
                            ->where('period_id', $targetPeriod->id)
                            ->whereDate('date', $dateString)
                            ->first();

                        if ($existingException === null) {
                            $targetPeriod->calendarExceptions()->create([
                                'date' => $dateString,
                                'type' => $type,
                                'note' => $noteValue,
                            ]);
                            $exceptionsCreated++;
                        } elseif ($existingException->type !== $type || $existingException->note !== $noteValue) {
                            $existingException->update([
                                'type' => $type,
                                'note' => $noteValue,
                            ]);
                            $exceptionsUpdated++;
                        } else {
                            $skipped++;
                        }

                        $affectedPeriodIds[$targetPeriod->id] = true;
                    }
                }
            }
        });

        $affectedIds = array_keys($affectedPeriodIds);
        if ($affectedIds !== []) {
            Period::query()
                ->whereIn('id', $affectedIds)
                ->with(['scheduleVersions' => fn ($q) => $q->where('status', ScheduleVersionStatus::Official)])
                ->get()
                ->each(function (Period $period): void {
                    $official = $period->scheduleVersions->first();
                    if ($official !== null) {
                        $this->blockBuilder->rebuild($official);
                    }
                });

            AvailabilityCache::bust();
        }

        return [
            'periods_created' => $periodsCreated,
            'periods_updated' => $periodsUpdated,
            'exceptions_created' => $exceptionsCreated,
            'exceptions_updated' => $exceptionsUpdated,
            'skipped' => $skipped,
            'affected_period_ids' => array_map('intval', $affectedIds),
            'errors' => $errors,
        ];
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<string>>  $rows
     */
    private function populateTableSheet(Worksheet $sheet, array $headers, array $rows): void
    {
        $colCount = count($headers);
        $lastCol = Coordinate::stringFromColumnIndex($colCount);

        foreach ($headers as $idx => $header) {
            $cell = Coordinate::stringFromColumnIndex($idx + 1).'1';
            $sheet->setCellValueExplicit($cell, $header, DataType::TYPE_STRING);
        }

        $sheet->getStyle("A1:{$lastCol}1")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '052778']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(24);
        $sheet->freezePane('A2');

        foreach ($rows as $rowIndex => $row) {
            $excelRow = $rowIndex + 2;
            foreach ($headers as $colIdx => $_) {
                $cell = Coordinate::stringFromColumnIndex($colIdx + 1).$excelRow;
                $sheet->setCellValueExplicit($cell, (string) ($row[$colIdx] ?? ''), DataType::TYPE_STRING);
            }
        }

        $lastRow = max(1, count($rows) + 1);
        $sheet->getStyle("A1:{$lastCol}{$lastRow}")->applyFromArray([
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => 'E0E6F0'],
                ],
            ],
        ]);

        for ($col = 1; $col <= $colCount; $col++) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($col))->setAutoSize(true);
        }
    }

    private function streamSpreadsheet(Spreadsheet $spreadsheet, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($spreadsheet): void {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * @return list<string>
     */
    private function readNormalizedHeaders(Worksheet $sheet): array
    {
        $raw = $sheet->toArray(null, true, true, false);
        if ($raw === [] || ! is_array($raw[0])) {
            return [];
        }

        return array_map(fn ($value): string => $this->normalizeHeaderKey((string) $value), $raw[0]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readTableRows(Worksheet $sheet): array
    {
        $raw = $sheet->toArray(null, true, false, false);
        if (count($raw) < 2 || ! is_array($raw[0])) {
            return [];
        }

        $headers = array_map(fn ($value): string => $this->normalizeHeaderKey((string) $value), $raw[0]);
        $rows = [];

        foreach (array_slice($raw, 1) as $cells) {
            if (! is_array($cells)) {
                continue;
            }

            $assoc = [];
            foreach ($headers as $idx => $key) {
                if ($key === '') {
                    continue;
                }
                $assoc[$key] = $cells[$idx] ?? null;
            }
            $rows[] = $assoc;
        }

        return $rows;
    }

    private function normalizeHeaderKey(string $header): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', Str::lower(trim($header))), '_');
    }

    /**
     * @param  list<string>  $headers
     */
    private function looksLikePeriodHeaders(array $headers): bool
    {
        $hasName = count(array_intersect($headers, ['nama_semester', 'semester', 'name', 'periode'])) > 0;
        $hasDates = count(array_intersect($headers, ['mulai_kuliah', 'start_date', 'mulai'])) > 0
            && count(array_intersect($headers, ['akhir_kuliah', 'end_date', 'akhir', 'selesai'])) > 0;

        return $hasName && $hasDates;
    }

    /**
     * @param  list<string>  $headers
     */
    private function looksLikeHolidayHeaders(array $headers): bool
    {
        return count(array_intersect($headers, ['tanggal', 'date'])) > 0;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $candidates
     */
    private function pickColumn(array $row, array $candidates): mixed
    {
        foreach ($candidates as $key) {
            if (array_key_exists($key, $row)) {
                return $row[$key];
            }
        }

        return null;
    }

    private function parseDate(mixed $value): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        if (is_numeric($value) && (float) $value > 20000) {
            try {
                return CarbonImmutable::instance(ExcelDate::excelToDateTimeObject((float) $value))->startOfDay();
            } catch (Throwable) {
                return null;
            }
        }

        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }

        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'Y/m/d', 'd.m.Y'] as $format) {
            try {
                $parsed = CarbonImmutable::createFromFormat($format, $text);
                if ($parsed !== false && $parsed->format($format) === $text) {
                    return $parsed->startOfDay();
                }
            } catch (Throwable) {
                // Coba format berikutnya.
            }
        }

        try {
            return CarbonImmutable::parse($text)->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Validasi pasangan tanggal mulai/selesai ujian agar tidak tersimpan parsial atau diam-diam terbuang.
     *
     * @param  list<string>  $errors
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveExamRange(
        mixed $rawStart,
        mixed $rawEnd,
        CarbonImmutable $periodStart,
        CarbonImmutable $periodEnd,
        string $contextLabel,
        array &$errors,
    ): array {
        $hasStart = $rawStart !== null && trim((string) $rawStart) !== '';
        $hasEnd = $rawEnd !== null && trim((string) $rawEnd) !== '';

        if (! $hasStart && ! $hasEnd) {
            return [null, null];
        }

        if (! $hasStart || ! $hasEnd) {
            $errors[] = "{$contextLabel} tidak lengkap (harus mengisi tanggal mulai dan selesai) sehingga diabaikan.";

            return [null, null];
        }

        $parsedStart = $this->parseOptionalDateInRange($rawStart, $periodStart, $periodEnd);
        $parsedEnd = $this->parseOptionalDateInRange($rawEnd, $periodStart, $periodEnd);

        if ($parsedStart === null || $parsedEnd === null || $parsedEnd->lessThan($parsedStart)) {
            $errors[] = "{$contextLabel} tidak valid atau di luar rentang kuliah sehingga diabaikan.";

            return [null, null];
        }

        return [$parsedStart->toDateString(), $parsedEnd->toDateString()];
    }

    private function parseOptionalDateInRange(mixed $value, CarbonImmutable $start, CarbonImmutable $end): ?CarbonImmutable
    {
        $parsed = $this->parseDate($value);
        if ($parsed === null) {
            return null;
        }

        if ($parsed->lessThan($start) || $parsed->greaterThan($end)) {
            return null;
        }

        return $parsed;
    }

    private function parseExceptionType(string $raw): CalendarExceptionType
    {
        $normalized = Str::lower(Str::squish($raw));

        return match (true) {
            in_array($normalized, ['no_class', 'tidak ada perkuliahan', 'tidak ada kuliah', 'tanpa kuliah', 'cuti kuliah'], true) => CalendarExceptionType::NoClass,
            str_contains($normalized, 'tidak ada') => CalendarExceptionType::NoClass,
            default => CalendarExceptionType::Holiday,
        };
    }
}
