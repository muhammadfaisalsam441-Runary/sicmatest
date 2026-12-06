<?php

namespace App\Services\Scheduling;

use App\Enums\RoomBlockSource;
use App\Enums\ScheduleVersionStatus;
use App\Enums\SessionPhase;
use App\Models\Academic\Period;
use App\Models\Academic\SessionReschedule;
use App\Models\Room\RoomBlock;
use App\Models\Scheduling\ScheduleSession;
use App\Models\Scheduling\ScheduleVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Mengubah sesi mingguan sebuah versi jadwal menjadi blok ruang per tanggal (room_blocks).
 *
 * Dipakai SchedulePublisher saat menetapkan jadwal (Fase 8) dan seeder demo.
 */
class ScheduleBlockBuilder
{
    /**
     * Bangun ulang semua blok jadwal milik versi ini dalam satu transaksi.
     *
     * - Hanya sesi luring yang punya ruang, hari, dan jam (B14, B15).
     * - Sesi gabungan beberapa kelas tetap satu sesi → satu blok per kemunculan (B14).
     * - Tanggal pada calendar_exceptions periode dilewati.
     * - Fase sebelum/sesudah UTS dibatasi oleh tanggal UTS; jika tanggal UTS belum diketahui,
     *   sesi tetap diblok sepanjang periode agar tidak ada pemesanan yang bentrok.
     *
     * @return int Jumlah blok yang dibuat.
     */
    public function rebuild(ScheduleVersion $version): int
    {
        $version->loadMissing(['period.calendarExceptions', 'sessions']);

        $rows = $this->occurrences($version);

        DB::transaction(function () use ($version, $rows): void {
            $existingBlocks = RoomBlock::query()
                ->whereBelongsTo($version, 'scheduleVersion')
                ->where('source_type', RoomBlockSource::Schedule)
                ->where(fn ($query) => $query->where('is_active', true)->orWhereNotNull('released_at'))
                ->get(['source_id', 'room_id', 'start_at', 'end_at', 'is_active', 'released_at', 'released_by', 'release_reason'])
                ->keyBy(fn (RoomBlock $block): string => "{$block->source_id}|{$block->start_at->format('Y-m-d H:i:s')}");

            $rows = array_map(function (array $row) use ($existingBlocks): array {
                $existing = $existingBlocks->get("{$row['source_id']}|{$row['start_at']}");

                $row['released_at'] = null;
                $row['released_by'] = null;
                $row['release_reason'] = null;

                if ($existing !== null && $existing->released_at !== null) {
                    $row['is_active'] = false;
                    $row['released_at'] = $existing->released_at->format('Y-m-d H:i:s');
                    $row['released_by'] = $existing->released_by;
                    $row['release_reason'] = $existing->release_reason;
                } elseif ($existing !== null && $existing->is_active && $existing->room_id === $row['room_id']) {
                    $existingEnd = $existing->end_at->format('Y-m-d H:i:s');

                    if ($existingEnd < $row['end_at']) {
                        $row['end_at'] = $existingEnd;
                    }
                }

                return $row;
            }, $rows);

            RoomBlock::query()
                ->whereBelongsTo($version, 'scheduleVersion')
                ->where('source_type', RoomBlockSource::Schedule)
                ->delete();

            foreach (array_chunk($rows, 500) as $chunk) {
                RoomBlock::query()->insert($chunk);
            }
        });

        return count($rows);
    }

    /**
     * Kemunculan blok ruang per tanggal untuk versi ini (tanpa menyimpan). Dipakai juga ScheduleValidator
     * untuk memeriksa bentrok draf dengan reservasi (B10).
     *
     * @return list<array{room_id: int, start_at: string, end_at: string, source_type: string, source_id: int, schedule_version_id: int, is_active: bool, created_at: string, updated_at: string}>
     */
    public function occurrences(ScheduleVersion $version): array
    {
        $period = $version->period;

        if ($period->start_date === null || $period->end_date === null) {
            return [];
        }

        $skippedDates = $period->calendarExceptions
            ->mapWithKeys(fn ($exception): array => [$exception->date->toDateString() => true]);

        $from = CarbonImmutable::parse($version->effective_from->toDateString());
        $to = CarbonImmutable::parse(($version->effective_to ?? $period->end_date)->toDateString());

        if ($from->lessThan($period->start_date)) {
            $from = CarbonImmutable::parse($period->start_date->toDateString());
        }

        if ($to->greaterThan($period->end_date)) {
            $to = CarbonImmutable::parse($period->end_date->toDateString());
        }

        $timestamp = now()->format('Y-m-d H:i:s');
        $rows = [];

        // Pertemuan yang dipindah Keti tetap dicatat, tetapi nonaktif agar ruang aslinya tetap terbuka.
        $version->loadMissing('sessions.participants');
        $reschedules = SessionReschedule::query()->active()
            ->whereBetween('original_start_at', [$from->startOfWeek(), $to->endOfWeek()->endOfDay()])
            ->get();
        $isOfficial = $version->status === ScheduleVersionStatus::Official;
        $matchedRescheduleIds = [];
        $versionSessionIds = $version->sessions->pluck('id')->flip();
        $candidates = [];

        foreach ($version->sessions as $session) {
            if (! $session->blocksRoom() || ! in_array($session->day_of_week, config('sicma.scheduler.days'), true)) {
                continue;
            }

            for ($date = $this->firstWeekday($from, $session->day_of_week); $date->lessThanOrEqualTo($to); $date = $date->addWeek()) {
                if ($skippedDates->has($date->toDateString()) || ! $this->phaseCovers($session, $date, $period)) {
                    continue;
                }

                $start = $date->addMinutes($session->start_minute);
                $end = $date->addMinutes($session->end_minute);

                $matchingReschedule = $reschedules->first(
                    fn (SessionReschedule $reschedule): bool => ! in_array($reschedule->id, $matchedRescheduleIds, true)
                        && $reschedule->schedule_session_id === $session->id
                        && $reschedule->matches($session, $start),
                ) ?? $reschedules->first(
                    fn (SessionReschedule $reschedule): bool => ! in_array($reschedule->id, $matchedRescheduleIds, true)
                        && $reschedule->matches($session, $start),
                );

                if ($matchingReschedule !== null) {
                    $matchedRescheduleIds[] = $matchingReschedule->id;
                }

                $candidates[] = [
                    'session' => $session,
                    'date' => $date,
                    'start' => $start,
                    'end' => $end,
                    'reschedule' => $matchingReschedule,
                ];
            }
        }

        foreach ($candidates as $candidate) {
            /** @var ScheduleSession $session */
            $session = $candidate['session'];
            /** @var CarbonImmutable $date */
            $date = $candidate['date'];
            /** @var CarbonImmutable $start */
            $start = $candidate['start'];
            /** @var CarbonImmutable $end */
            $end = $candidate['end'];
            /** @var SessionReschedule|null $matchingReschedule */
            $matchingReschedule = $candidate['reschedule'];

            if (! $matchingReschedule) {
                $sameWeekReschedules = $reschedules->filter(function (SessionReschedule $r) use ($session, $date, $matchedRescheduleIds, $versionSessionIds): bool {
                    if (in_array($r->id, $matchedRescheduleIds, true)) {
                        return false;
                    }

                    if ($r->schedule_session_id !== null
                        && $versionSessionIds->has($r->schedule_session_id)
                        && $r->schedule_session_id !== $session->id) {
                        return false;
                    }

                    $sameOffering = ($r->course_offering_id !== null && $session->course_offering_id !== null)
                        ? $r->course_offering_id === $session->course_offering_id
                        : ($r->session_title === $session->title && $r->participant_key === SessionReschedule::participantKey($session->participants->modelKeys()));

                    return $sameOffering && $r->original_start_at->startOfWeek()->equalTo($date->startOfWeek());
                });

                if ($sameWeekReschedules->count() === 1) {
                    $matchingReschedule = $sameWeekReschedules->first();
                } elseif ($sameWeekReschedules->count() > 1) {
                    $matchingReschedule = $sameWeekReschedules->firstWhere('schedule_session_id', $session->id)
                        ?? $sameWeekReschedules->sortBy(fn ($r) => abs($r->original_start_at->dayOfWeekIso - $session->day_of_week))->first();
                }

                if ($matchingReschedule !== null) {
                    $matchedRescheduleIds[] = $matchingReschedule->id;
                }
            }

            $moved = $matchingReschedule !== null;

            if ($moved && $isOfficial) {
                if ($matchingReschedule->original_start_at->format('Y-m-d H:i') !== $start->format('Y-m-d H:i')
                    || $matchingReschedule->original_room_id !== $session->room_id
                    || $matchingReschedule->schedule_session_id !== $session->id) {
                    $matchingReschedule->update([
                        'original_start_at' => $start,
                        'original_end_at' => $end,
                        'original_room_id' => $session->room_id,
                        'schedule_session_id' => $session->id,
                    ]);
                }
            }

            $rows[] = [
                'room_id' => $session->room_id,
                'start_at' => $start->format('Y-m-d H:i:s'),
                'end_at' => $end->format('Y-m-d H:i:s'),
                'source_type' => RoomBlockSource::Schedule->value,
                'source_id' => $session->id,
                'schedule_version_id' => $version->id,
                'is_active' => ! $moved,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ];
        }

        return $rows;
    }

    /**
     * Tanggal pertama pada atau setelah $from yang jatuh pada hari ISO tersebut (1 = Senin).
     */
    private function firstWeekday(CarbonImmutable $from, int $dayOfWeekIso): CarbonImmutable
    {
        return $from->addDays(($dayOfWeekIso - $from->dayOfWeekIso + 7) % 7);
    }

    private function phaseCovers(ScheduleSession $session, CarbonImmutable $date, Period $period): bool
    {
        return match ($session->phase) {
            SessionPhase::Full => true,
            SessionPhase::BeforeUts => $period->uts_start === null || $date->lessThan($period->uts_start),
            SessionPhase::AfterUts => $period->uts_end === null || $date->greaterThan($period->uts_end),
        };
    }
}
