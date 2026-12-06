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
     *         room: ?Room,
     *         source_type: 'reservation'|'schedule',
     *         title: string,
     *         class_label: string,
     *         pic_label: string,
     *         has_active_keti: bool,
     *         start_at: CarbonImmutable,
     *         end_at: CarbonImmutable,
     *         checkin: ?RoomCheckin,
     *         checkin_status: 'verified'|'pending_review'|'flagged'|'overdue_checkin'|'awaiting_checkin'|'no_keti'|'upcoming'|'missed'|'released'|'closed',
     *         can_release: bool,
     *         is_released: bool,
     *         release_reason: ?string,
     *         released_at: ?CarbonImmutable
     *     }>,
     *     summary: array{
     *         active_now: int,
     *         verified: int,
     *         pending_review: int,
     *         overdue_checkin: int,
     *         flagged: int,
     *         needs_review: int,
     *         released: int,
     *         total: int
     *     }
     * }
     */
    public function forDate(CarbonImmutable $date, ?int $roomId = null, ?string $type = null, ?string $statusFilter = null): array
    {
        $timezone = (string) config('app.timezone');
        $day = CarbonImmutable::instance($date)->setTimezone($timezone)->startOfDay();
        $dayStart = $day->startOfDay();
        $dayEnd = $day->endOfDay();
        $now = CarbonImmutable::now($timezone);

        $allowedSources = match ($type) {
            'reservation' => [RoomBlockSource::Reservation],
            'schedule' => [RoomBlockSource::Schedule],
            default => [RoomBlockSource::Schedule, RoomBlockSource::Reservation],
        };

        $blocks = RoomBlock::query()
            ->with(['room', 'checkin.submitter'])
            ->where(fn (Builder $query): Builder => $query
                ->where('is_active', true)
                ->orWhere(fn (Builder $released): Builder => $released
                    ->where('source_type', RoomBlockSource::Schedule)
                    ->whereNotNull('released_at')))
            ->overlapping($dayStart, $dayEnd)
            ->whereIn('source_type', $allowedSources)
            ->where(fn (Builder $query): Builder => $query
                ->where('source_type', '!=', RoomBlockSource::Schedule)
                ->orWhereIn('schedule_version_id', ScheduleVersion::query()->published()->select('id')))
            ->when($roomId !== null, fn (Builder $query): Builder => $query->where('room_id', $roomId))
            ->orderBy('start_at')
            ->get();

        if ($blocks->isEmpty()) {
            return [
                'items' => collect(),
                'summary' => [
                    'active_now' => 0,
                    'verified' => 0,
                    'pending_review' => 0,
                    'overdue_checkin' => 0,
                    'flagged' => 0,
                    'needs_review' => 0,
                    'released' => 0,
                    'total' => 0,
                ],
            ];
        }

        $scheduleIds = $blocks->where('source_type', RoomBlockSource::Schedule)->pluck('source_id')->filter()->unique()->values()->all();
        $reservationIds = $blocks->where('source_type', RoomBlockSource::Reservation)->pluck('source_id')->filter()->unique()->values()->all();
        $roomIds = $blocks->pluck('room_id')->filter()->unique()->values()->all();

        $sessions = $scheduleIds === []
            ? collect()
            : ScheduleSession::query()->with(['participants'])->whereKey($scheduleIds)->get()->keyBy('id');

        $reservations = $reservationIds === []
            ? collect()
            : Reservation::query()->with(['classGroup', 'creator', 'sessionReschedule', 'checkin.submitter'])->whereKey($reservationIds)->get()->keyBy('id');

        $closureBlocksByRoom = $roomIds === []
            ? collect()
            : RoomBlock::query()
                ->where('source_type', RoomBlockSource::Closure)
                ->active()
                ->overlapping($dayStart, $dayEnd)
                ->whereIn('room_id', $roomIds)
                ->get(['room_id', 'start_at', 'end_at'])
                ->groupBy('room_id');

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
            : ClassGroup::withTrashed()->whereKey($rescheduleClassIds->unique()->all())->orderBy('name')->get()->keyBy('id');

        $activeKetisByClass = $this->activeKetisByClass($classGroupIds, $day);

        $scheduleCheckins = $scheduleIds === []
            ? collect()
            : RoomCheckin::query()
                ->with(['submitter'])
                ->where('source_type', 'schedule')
                ->whereDate('occurrence_date', $day->toDateString())
                ->whereIn('schedule_session_id', $scheduleIds)
                ->get()
                ->keyBy(fn (RoomCheckin $checkin): string => "{$checkin->schedule_session_id}|{$checkin->room_id}");

        $items = $blocks->map(function (RoomBlock $block) use ($sessions, $reservations, $rescheduleClasses, $activeKetisByClass, $scheduleCheckins, $closureBlocksByRoom, $now, $timezone): array {
            $sourceType = $block->source_type === RoomBlockSource::Reservation ? 'reservation' : 'schedule';
            $startAt = CarbonImmutable::instance($block->start_at)->setTimezone($timezone);
            $endAt = CarbonImmutable::instance($block->end_at)->setTimezone($timezone);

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

            $isReleased = $sourceType === 'schedule' && $block->released_at !== null;
            $isClosed = $sourceType === 'schedule'
                && $closureBlocksByRoom->get($block->room_id, collect())->contains(
                    fn (RoomBlock $closure): bool => $closure->start_at->lessThan($endAt) && $closure->end_at->greaterThan($startAt)
                );

            $checkinStatus = $this->resolveCheckinStatus(
                $sourceType,
                $startAt,
                $endAt,
                $now,
                $checkin,
                $hasActiveKeti,
                $isReleased,
                $isClosed,
            );
            $canRelease = $sourceType === 'schedule'
                && $block->is_active
                && ! $isReleased
                && ! $isClosed
                && $checkin === null
                && $startAt->isSameDay($now)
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
                'is_released' => $isReleased,
                'release_reason' => $block->release_reason,
                'released_at' => $block->released_at,
            ];
        })->sortBy([
            fn (array $a, array $b): int => $a['start_at'] <=> $b['start_at'],
            fn (array $a, array $b): int => strnatcmp($a['room']?->name ?? '', $b['room']?->name ?? ''),
        ])->values();

        $verified = $items->where('checkin_status', 'verified')->count();
        $pendingReview = $items->where('checkin_status', 'pending_review')->count();
        $flagged = $items->where('checkin_status', 'flagged')->count();

        $summary = [
            'active_now' => $items->filter(fn (array $item): bool => $this->isLiveItem($item, $now))->count(),
            'verified' => $verified,
            'pending_review' => $pendingReview,
            'overdue_checkin' => $items->where('checkin_status', 'overdue_checkin')->count(),
            'flagged' => $flagged,
            'needs_review' => $pendingReview + $flagged,
            'released' => $items->where('checkin_status', 'released')->count(),
            'total' => $items->count(),
        ];

        if ($statusFilter !== null && $statusFilter !== '') {
            $items = match ($statusFilter) {
                'active_now' => $items->filter(fn (array $item): bool => $this->isLiveItem($item, $now))->values(),
                'needs_review' => $items->filter(fn (array $item): bool => in_array($item['checkin_status'], ['pending_review', 'flagged'], true))->values(),
                default => $items->where('checkin_status', $statusFilter)->values(),
            };
        }

        return [
            'items' => $items,
            'summary' => $summary,
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function isLiveItem(array $item, CarbonImmutable $now): bool
    {
        return ! in_array($item['checkin_status'], ['released', 'closed'], true)
            && $item['start_at']->lessThanOrEqualTo($now)
            && $item['end_at']->greaterThan($now);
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
     * @return 'verified'|'pending_review'|'flagged'|'overdue_checkin'|'awaiting_checkin'|'no_keti'|'upcoming'|'missed'|'released'|'closed'
     */
    private function resolveCheckinStatus(
        string $sourceType,
        CarbonImmutable $startAt,
        CarbonImmutable $endAt,
        CarbonImmutable $now,
        ?RoomCheckin $checkin,
        bool $hasActiveKeti,
        bool $isReleased,
        bool $isClosed,
    ): string {
        if ($isReleased) {
            return 'released';
        }

        if ($checkin !== null) {
            return match ($checkin->verification_status) {
                CheckinVerificationStatus::Flagged => 'flagged',
                CheckinVerificationStatus::Verified => 'verified',
                CheckinVerificationStatus::Submitted => 'pending_review',
            };
        }

        if ($isClosed) {
            return 'closed';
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
