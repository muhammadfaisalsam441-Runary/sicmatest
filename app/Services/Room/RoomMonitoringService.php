<?php

namespace App\Services\Room;

use App\Enums\CheckinVerificationStatus;
use App\Enums\RoomBlockSource;
use App\Enums\UserRole;
use App\Models\Academic\ClassGroup;
use App\Models\Reservation\Reservation;
use App\Models\Room\Room;
use App\Models\Room\RoomBlock;
use App\Models\Room\RoomCheckin;
use App\Models\Scheduling\ScheduleSession;
use App\Models\Scheduling\ScheduleVersion;
use App\Models\User\ClassRepresentative;
use App\Models\User\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Layanan pemantauan penggunaan ruang dan status check-in harian untuk Panel Admin.
 */
class RoomMonitoringService
{
    /**
     * Susun daftar blok ruang terjadwal & reservasi beserta ringkasan status check-in pada tanggal tertentu.
     *
     * @return array{
     *     items: Collection<int, array{
     *         block: RoomBlock,
     *         room: Room,
     *         source_type: 'reservation'|'schedule',
     *         title: string,
     *         class_label: string,
     *         pic_label: string,
     *         has_active_keti: bool,
     *         start_at: CarbonImmutable,
     *         end_at: CarbonImmutable,
     *         checkin: ?RoomCheckin,
     *         checkin_status: 'verified'|'flagged'|'overdue_checkin'|'awaiting_checkin'|'no_keti'|'upcoming'|'missed',
     *         can_release: bool
     *     }>,
     *     summary: array{active_now: int, checked_in: int, overdue_checkin: int, flagged: int, total: int}
     * }
     */
    public function forDate(CarbonImmutable $date, ?int $roomId = null, ?string $type = null, ?string $statusFilter = null): array
    {
        $day = CarbonImmutable::instance($date)->setTimezone(config('app.timezone'))->startOfDay();
        $dayStart = $day->startOfDay();
        $dayEnd = $day->endOfDay();
        $now = CarbonImmutable::now();

        $allowedSources = match ($type) {
            'reservation' => [RoomBlockSource::Reservation],
            'schedule' => [RoomBlockSource::Schedule],
            default => [RoomBlockSource::Schedule, RoomBlockSource::Reservation],
        };

        $blocks = RoomBlock::query()
            ->with(['room.building', 'checkin.submitter', 'checkin.reviewer'])
            ->active()
            ->overlapping($dayStart, $dayEnd)
            ->whereIn('source_type', $allowedSources)
            ->where(fn (Builder $query): Builder => $query
                ->where('source_type', '!=', RoomBlockSource::Schedule)
                ->orWhereNull('schedule_version_id')
                ->orWhereIn('schedule_version_id', ScheduleVersion::query()->published()->select('id')))
            ->when($roomId !== null, fn (Builder $query): Builder => $query->where('room_id', $roomId))
            ->orderBy('start_at')
            ->get();

        if ($blocks->isEmpty()) {
            return [
                'items' => collect(),
                'summary' => [
                    'active_now' => 0,
                    'checked_in' => 0,
                    'overdue_checkin' => 0,
                    'flagged' => 0,
                    'total' => 0,
                ],
            ];
        }

        $scheduleIds = $blocks->where('source_type', RoomBlockSource::Schedule)->pluck('source_id')->filter()->unique()->values()->all();
        $reservationIds = $blocks->where('source_type', RoomBlockSource::Reservation)->pluck('source_id')->filter()->unique()->values()->all();

        $sessions = $scheduleIds === []
            ? collect()
            : ScheduleSession::query()->with(['participants', 'lecturers'])->whereKey($scheduleIds)->get()->keyBy('id');

        $reservations = $reservationIds === []
            ? collect()
            : Reservation::query()->with(['classGroup', 'creator', 'sessionReschedule', 'checkin.submitter', 'checkin.reviewer'])->whereKey($reservationIds)->get()->keyBy('id');

        $rescheduleClassIds = $reservations
            ->map(fn (Reservation $reservation): ?string => $reservation->sessionReschedule?->participant_key)
            ->filter()
            ->flatMap(fn (string $key): array => array_filter(explode(',', $key)))
            ->map(fn (string $id): int => (int) $id);

        $classGroupIds = $sessions->flatMap(fn (ScheduleSession $session): array => $session->participants->modelKeys())
            ->merge($reservations->pluck('class_group_id')->filter())
            ->merge($rescheduleClassIds)
            ->unique()
            ->values();

        $rescheduleClasses = $rescheduleClassIds->isEmpty()
            ? collect()
            : ClassGroup::query()->whereKey($rescheduleClassIds->unique()->all())->orderBy('name')->get()->keyBy('id');

        $activeKetisByClass = $this->activeKetisByClass($classGroupIds, $day);

        $scheduleCheckins = $scheduleIds === []
            ? collect()
            : RoomCheckin::query()
                ->with(['submitter', 'reviewer'])
                ->where('source_type', 'schedule')
                ->whereDate('occurrence_date', $day->toDateString())
                ->whereIn('schedule_session_id', $scheduleIds)
                ->get()
                ->keyBy(fn (RoomCheckin $checkin): string => "{$checkin->schedule_session_id}|{$checkin->room_id}");

        $items = $blocks->map(function (RoomBlock $block) use ($sessions, $reservations, $rescheduleClasses, $activeKetisByClass, $scheduleCheckins, $now): array {
            $sourceType = $block->source_type === RoomBlockSource::Reservation ? 'reservation' : 'schedule';
            $startAt = CarbonImmutable::instance($block->start_at);
            $endAt = CarbonImmutable::instance($block->end_at);

            if ($sourceType === 'reservation') {
                /** @var Reservation|null $reservation */
                $reservation = $reservations->get($block->source_id);
                $checkin = $reservation?->checkin ?? $block->checkin;

                $reschedule = $reservation?->sessionReschedule;
                if ($reschedule !== null) {
                    $title = 'Kuliah Pengganti: '.$reschedule->session_title;
                    $participantIds = array_map('intval', array_filter(explode(',', $reschedule->participant_key)));
                    $classNames = collect($participantIds)
                        ->map(fn (int $id): ?string => $rescheduleClasses->get($id)?->name)
                        ->filter()
                        ->values();
                    $classLabel = $classNames->isNotEmpty()
                        ? $classNames->implode(' + ')
                        : ($reservation->classGroup?->name ?? '—');
                    $classKetis = collect($participantIds)
                        ->flatMap(fn (int $id): Collection => $activeKetisByClass->get($id, collect()))
                        ->unique('id');
                } else {
                    $title = $reservation?->purpose ?? 'Reservasi';
                    $classLabel = $reservation?->classGroup?->name ?? '—';
                    $classKetis = $reservation?->class_group_id !== null
                        ? $activeKetisByClass->get($reservation->class_group_id, collect())
                        : collect();
                }

                $hasActiveKeti = $classKetis->isNotEmpty() || $reservation?->creator !== null;
                $picLabel = $reservation?->creator?->name
                    ?? ($classKetis->isNotEmpty() ? $classKetis->pluck('name')->unique()->implode(', ') : 'Belum ada Keti');
            } else {
                /** @var ScheduleSession|null $session */
                $session = $sessions->get($block->source_id);
                $checkin = $block->checkin ?? $scheduleCheckins->get("{$block->source_id}|{$block->room_id}");

                $title = $session?->title ?? 'Kuliah terjadwal';
                $classLabel = $session !== null && $session->participants->isNotEmpty()
                    ? $session->participants->pluck('name')->implode(' + ')
                    : '—';

                $classKetis = $session !== null
                    ? $session->participants
                        ->flatMap(fn (ClassGroup $group): Collection => $activeKetisByClass->get($group->id, collect()))
                        ->unique('id')
                    : collect();

                $hasActiveKeti = $classKetis->isNotEmpty();
                $picLabel = $hasActiveKeti
                    ? $classKetis->pluck('name')->unique()->implode(', ')
                    : 'Belum ada Keti';
            }

            $checkinStatus = $this->resolveCheckinStatus($sourceType, $startAt, $endAt, $now, $checkin, $hasActiveKeti);
            $canRelease = $sourceType === 'schedule'
                && $block->is_active
                && $checkin === null
                && $endAt->greaterThan($now);

            return [
                'block' => $block,
                'room' => $block->room,
                'source_type' => $sourceType,
                'title' => $title,
                'class_label' => $classLabel,
                'pic_label' => $picLabel,
                'has_active_keti' => $hasActiveKeti,
                'start_at' => $startAt,
                'end_at' => $endAt,
                'checkin' => $checkin,
                'checkin_status' => $checkinStatus,
                'can_release' => $canRelease,
            ];
        })->sortBy([
            fn (array $a, array $b): int => $a['start_at'] <=> $b['start_at'],
            fn (array $a, array $b): int => strnatcmp($a['room']->name, $b['room']->name),
        ])->values();

        $summary = [
            'active_now' => $items->filter(fn (array $item): bool => $item['start_at']->lessThanOrEqualTo($now) && $item['end_at']->greaterThan($now))->count(),
            'checked_in' => $items->where('checkin_status', 'verified')->count(),
            'overdue_checkin' => $items->where('checkin_status', 'overdue_checkin')->count(),
            'flagged' => $items->where('checkin_status', 'flagged')->count(),
            'total' => $items->count(),
        ];

        if ($statusFilter !== null && $statusFilter !== '') {
            $items = $statusFilter === 'active_now'
                ? $items->filter(fn (array $item): bool => $item['start_at']->lessThanOrEqualTo($now) && $item['end_at']->greaterThan($now))->values()
                : $items->where('checkin_status', $statusFilter)->values();
        }

        return [
            'items' => $items,
            'summary' => $summary,
        ];
    }

    /**
     * @param  Collection<int, int>  $classGroupIds
     * @return Collection<int, Collection<int, User>>
     */
    private function activeKetisByClass(Collection $classGroupIds, CarbonImmutable $date): Collection
    {
        if ($classGroupIds->isEmpty()) {
            return collect();
        }

        return ClassRepresentative::query()
            ->activeOn($date)
            ->whereIn('class_group_id', $classGroupIds->all())
            ->whereHas('user', fn (Builder $query): Builder => $query
                ->where('role', UserRole::Keti)
                ->where('is_active', true))
            ->with('user')
            ->get()
            ->groupBy('class_group_id')
            ->map(fn (Collection $reps): Collection => $reps->pluck('user')->filter()->values());
    }

    /**
     * @param  'reservation'|'schedule'  $sourceType
     * @return 'verified'|'flagged'|'overdue_checkin'|'awaiting_checkin'|'no_keti'|'upcoming'|'missed'
     */
    private function resolveCheckinStatus(
        string $sourceType,
        CarbonImmutable $startAt,
        CarbonImmutable $endAt,
        CarbonImmutable $now,
        ?RoomCheckin $checkin,
        bool $hasActiveKeti,
    ): string {
        if ($checkin !== null) {
            return $checkin->verification_status === CheckinVerificationStatus::Flagged
                ? 'flagged'
                : 'verified';
        }

        if (! $hasActiveKeti) {
            return 'no_keti';
        }

        $openBefore = $sourceType === 'reservation'
            ? (int) config('sicma.reservation.checkin_open_minutes_before', 15)
            : (int) config('sicma.checkin.schedule_open_minutes_before', 15);
        $graceMinutes = $sourceType === 'reservation'
            ? (int) config('sicma.reservation.checkin_grace_minutes', 15)
            : (int) config('sicma.checkin.schedule_grace_minutes', 15);

        if ($now->greaterThanOrEqualTo($endAt)) {
            return 'missed';
        }

        if ($now->greaterThan($startAt->addMinutes($graceMinutes))) {
            return 'overdue_checkin';
        }

        if ($now->greaterThanOrEqualTo($startAt->subMinutes($openBefore))) {
            return 'awaiting_checkin';
        }

        return 'upcoming';
    }
}
