<?php

namespace App\Http\Controllers\Keti;

use App\Exceptions\DomainException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Keti\StoreReservationCheckinRequest;
use App\Http\Requests\Keti\StoreScheduleCheckinRequest;
use App\Models\Reservation\Reservation;
use App\Models\Room\RoomCheckin;
use App\Models\Scheduling\ScheduleSession;
use App\Services\Room\RoomCheckinService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Menangani unggah bukti foto check-in jadwal kuliah/reservasi dan akses foto privat untuk Keti.
 */
class CheckinController extends Controller
{
    public function storeReservation(
        StoreReservationCheckinRequest $request,
        Reservation $reservation,
        RoomCheckinService $checkins,
    ): RedirectResponse {
        try {
            $checkins->reuploadForReservation(
                $reservation,
                $request->user(),
                $request->file('photo'),
                $request->validated('note'),
            );
        } catch (DomainException $exception) {
            return back()
                ->withInput()
                ->with('error', $exception->getMessage())
                ->with('error_code', $exception->errorCode)
                ->with('toast', [
                    'type' => 'error',
                    'title' => 'Kirim ulang foto belum berhasil',
                    'message' => $exception->getMessage(),
                ]);
        }

        return redirect()->route('keti.reservations.show', $reservation)->with('toast', [
            'type' => 'success',
            'title' => 'Bukti foto diperbarui',
            'message' => 'Foto check-in baru berhasil dikirim untuk ditinjau ulang admin.',
        ]);
    }

    public function storeSchedule(StoreScheduleCheckinRequest $request, RoomCheckinService $checkins): RedirectResponse
    {
        $data = $request->validated();
        $session = ScheduleSession::query()
            ->with(['participants', 'room'])
            ->findOrFail($data['session_id']);
        $date = CarbonImmutable::parse($data['original_date']);

        try {
            $checkins->recordForScheduleSession(
                $session,
                $date,
                $request->user(),
                $request->file('photo'),
                $data['note'] ?? null,
            );
        } catch (DomainException $exception) {
            return back()
                ->withInput()
                ->with('error', $exception->getMessage())
                ->with('error_code', $exception->errorCode)
                ->with('toast', [
                    'type' => 'error',
                    'title' => 'Check-in foto belum berhasil',
                    'message' => $exception->getMessage(),
                ]);
        }

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Check-in foto tersimpan',
            'message' => 'Bukti kehadiran kelas di ruangan berhasil dicatat.',
        ]);
    }

    public function photo(Request $request, RoomCheckin $checkin): BinaryFileResponse
    {
        $user = $request->user();
        $classGroupId = $user?->isApprovedKeti() ? $user->activeClassGroup()?->id : null;

        if ($classGroupId === null) {
            abort(403);
        }

        $checkin->loadMissing(['scheduleSession.participants', 'reservation.sessionReschedule']);

        $authorized = $checkin->class_group_id === $classGroupId
            || ($checkin->schedule_session_id !== null
                && $checkin->scheduleSession?->participants->contains('id', $classGroupId) === true)
            || ($checkin->reservation?->sessionReschedule?->includesClassGroup($classGroupId) === true);

        abort_unless($authorized, 403);

        $disk = Storage::disk('local');
        abort_if(blank($checkin->photo_path) || ! $disk->exists($checkin->photo_path), 404);

        return response()->file($disk->path($checkin->photo_path), [
            'Content-Type' => $checkin->photo_mime ?: 'image/jpeg',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ])->setPrivate();
    }
}
