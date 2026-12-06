<?php

namespace App\Http\Controllers\Keti;

use App\Enums\RescheduleMode;
use App\Enums\ReservationStatus;
use App\Enums\RoomBlockSource;
use App\Enums\SessionMode;
use App\Enums\TeachingRole;
use App\Http\Controllers\Controller;
use App\Models\Academic\SessionReschedule;
use App\Models\Reservation\Reservation;
use App\Models\Room\RoomBlock;
use App\Models\Room\RoomCheckin;
use App\Models\Scheduling\ScheduleSession;
use App\Services\Academic\ClassScheduleService;
use App\Services\Academic\MeetingLocator;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class MyClassController extends Controller
{
    public function __invoke(Request $request, ClassScheduleService $schedules, MeetingLocator $locator): View
    {
        $request->validate(['tanggal' => ['nullable', 'date_format:Y-m-d']]);

        $classGroup = $request->user()->activeClassGroup();
        $dateParam = $request->query('tanggal');
        if ($dateParam === null) {
            $now = CarbonImmutable::now();
            $date = $now->isWeekend() ? $now->next(CarbonImmutable::MONDAY)->startOfDay() : $now->startOfDay();
        } else {
            $date = CarbonImmutable::parse($dateParam)->startOfDay();
        }
        $weekStart = $date->startOfWeek();
        $now = CarbonImmutable::now();

        $reservations = Reservation::query()
            ->whereDate('start_at', $date->toDateString())
            ->where('status', '!=', ReservationStatus::Cancelled)
            ->with(['room', 'sessionReschedule'])
            ->orderBy('start_at')
            ->get();

        $onlineReplacements = SessionReschedule::query()
            ->active()
            ->where('mode', RescheduleMode::Online)
            ->whereDate('target_start_at', $date->toDateString())
            ->with(['originalRoom', 'lecturers', 'session'])
            ->orderBy('target_start_at')
            ->get()
            ->filter(fn (SessionReschedule $reschedule): bool => $reschedule->includesClassGroup($classGroup->id)
                && ! $reschedule->effectiveStart()->equalTo(CarbonImmutable::instance($reschedule->original_start_at)))
            ->values();

        $officialVersion = $schedules->officialVersionOn($date);
        $scheduleBlocks = $officialVersion !== null
            ? RoomBlock::query()
                ->where('source_type', RoomBlockSource::Schedule)
                ->where('schedule_version_id', $officialVersion->id)
                ->where(fn ($query) => $query->where('is_active', true)->orWhereNotNull('released_at'))
                ->whereBetween('start_at', [$date, $date->endOfDay()])
                ->orderBy('is_active')
                ->orderBy('id')
                ->get()
                ->keyBy(fn (RoomBlock $block): string => "{$block->source_id}|{$block->start_at->format('Y-m-d H:i:s')}")
            : collect();

        $scheduleCheckins = RoomCheckin::query()
            ->where('source_type', 'schedule')
            ->whereDate('occurrence_date', $date->toDateString())
            ->with('submitter')
            ->get()
            ->keyBy('schedule_session_id');

        return view('keti.my-class', [
            'classGroup' => $classGroup,
            'date' => $date,
            'days' => collect(config('sicma.scheduler.days'))->map(fn (int $day): CarbonImmutable => $weekStart->addDays($day - 1)),
            'meetings' => $schedules->sessionsFor($classGroup, $date)->map(function (ScheduleSession $session) use ($date, $now, $locator, $scheduleBlocks, $scheduleCheckins): array {
                $session->loadMissing(['lecturers', 'participants', 'room.building']);
                $start = $date->addMinutes($session->start_minute);
                $scheduledEnd = $date->addMinutes($session->end_minute);
                $block = $session->blocksRoom()
                    ? $scheduleBlocks->get("{$session->id}|{$start->format('Y-m-d H:i:s')}")
                    : null;
                $isReleased = $block !== null && $block->released_at !== null;
                $blockEnd = ($block !== null && $block->is_active)
                    ? CarbonImmutable::instance($block->end_at)->min($scheduledEnd)
                    : $scheduledEnd;
                $reschedule = $session->blocksRoom() ? $locator->activeRescheduleFor($session, $start) : null;
                $reschedule?->loadMissing(['reservation.room', 'lecturers', 'originalRoom']);

                $sameSlotOnline = $reschedule !== null
                    && $reschedule->isOnline()
                    && $reschedule->effectiveStart()->equalTo($start);

                $finishedEarly = $session->blocksRoom() && $reschedule === null && ! $isReleased && $blockEnd->lessThan($scheduledEnd);
                $checkin = $session->blocksRoom() ? $scheduleCheckins->get($session->id) : null;
                $canCheckIn = $session->blocksRoom()
                    && $reschedule === null
                    && $block !== null
                    && $block->is_active
                    && ! $isReleased
                    && $now->greaterThanOrEqualTo($start->subMinutes((int) config('sicma.checkin.schedule_open_minutes_before', 15)))
                    && $now->lessThan($blockEnd);

                $rotation = $session->blocksRoom() ? $locator->rotationLecturerIds($session, $start) : null;
                $defaultLecturers = $session->blocksRoom() ? $locator->defaultLecturerIds($session, $start)->all() : [];

                return [
                    'session' => $session,
                    'start' => $start,
                    'end' => $scheduledEnd,
                    'actualEnd' => $blockEnd,
                    'finishedEarly' => $finishedEarly,
                    'is_released' => $isReleased,
                    'release_reason' => $isReleased ? $block->release_reason : null,
                    'reschedule' => $reschedule,
                    'checkin' => $checkin,
                    'canCheckIn' => $canCheckIn,
                    'canRestoreOnline' => $sameSlotOnline && $start->greaterThan($now),
                    'team' => $session->lecturers->map(fn ($lecturer): array => [
                        'id' => $lecturer->id,
                        'name' => $lecturer->name,
                        'role' => TeachingRole::from($lecturer->pivot->role)->label(),
                        'offTurn' => $rotation !== null && ! $rotation->contains($lecturer->id),
                    ])->all(),
                    'defaultLecturerIds' => $defaultLecturers,
                    'status' => match (true) {
                        $session->mode === SessionMode::Online => 'online',
                        $sameSlotOnline => 'switched_online',
                        $reschedule !== null => 'moved',
                        $isReleased => 'released',
                        $finishedEarly || $scheduledEnd->lessThanOrEqualTo($now) => 'finished',
                        $start->lessThanOrEqualTo($now) => 'ongoing',
                        default => 'upcoming',
                    },
                ];
            }),
            // Pengganti pertemuan kuliah yang diikuti kelas ini, termasuk yang dipindah Keti kelas gabungan lain.
            'replacements' => $reservations->filter(fn (Reservation $reservation): bool => $reservation->sessionReschedule !== null
                && in_array((string) $classGroup->id, explode(',', $reservation->sessionReschedule->participant_key), true))->values(),
            'onlineReplacements' => $onlineReplacements,
            'onlineIdempotencyKey' => (string) Str::uuid(),
            'reservations' => $reservations->filter(fn (Reservation $reservation): bool => $reservation->session_reschedule_id === null
                && $reservation->class_group_id === $classGroup->id)->values(),
        ]);
    }
}
