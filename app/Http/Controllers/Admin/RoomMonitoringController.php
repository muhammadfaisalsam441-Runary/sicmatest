<?php

namespace App\Http\Controllers\Admin;

use App\Enums\CheckinVerificationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ReleaseScheduleBlockRequest;
use App\Http\Requests\Admin\ReviewCheckinRequest;
use App\Models\Room\Room;
use App\Models\Room\RoomBlock;
use App\Models\Room\RoomCheckin;
use App\Services\Room\RoomCheckinService;
use App\Services\Room\RoomMonitoringService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Monitoring Ruang: pantau check-in foto kuliah terjadwal & reservasi, verifikasi bukti, serta bebaskan ruang kosong.
 */
class RoomMonitoringController extends Controller
{
    /**
     * @var list<string>
     */
    private const ALLOWED_STATUSES = [
        'active_now',
        'verified',
        'pending_review',
        'flagged',
        'needs_review',
        'overdue_checkin',
        'awaiting_checkin',
        'upcoming',
        'missed',
        'no_keti',
        'released',
        'closed',
    ];

    public function index(Request $request, RoomMonitoringService $monitoring): View
    {
        $date = $this->date($request);
        $roomId = $request->integer('ruang') ?: null;
        $rawType = (string) $request->query('jenis');
        $type = in_array($rawType, ['schedule', 'reservation'], true) ? $rawType : null;
        $rawStatus = trim((string) $request->query('status'));
        $statusFilter = in_array($rawStatus, self::ALLOWED_STATUSES, true) ? $rawStatus : null;

        $monitoringData = $monitoring->forDate($date, $roomId, $type, $statusFilter);

        return view('admin.monitoring.index', [
            'date' => $date,
            'items' => $monitoringData['items'],
            'summary' => $monitoringData['summary'],
            'rooms' => Room::query()->orderBy('name')->pluck('name', 'id'),
            'roomId' => $roomId,
            'type' => $type,
            'statusFilter' => $statusFilter,
            'nowWita' => CarbonImmutable::now(config('app.timezone')),
        ]);
    }

    public function photo(RoomCheckin $checkin): BinaryFileResponse
    {
        abort_if(blank($checkin->photo_path) || ! Storage::disk('local')->exists($checkin->photo_path), 404);

        return response()->file(Storage::disk('local')->path($checkin->photo_path), [
            'Content-Type' => $checkin->photo_mime ?: 'image/jpeg',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ])->setPrivate();
    }

    public function review(ReviewCheckinRequest $request, RoomCheckin $checkin, RoomCheckinService $checkins): RedirectResponse
    {
        $status = CheckinVerificationStatus::from((string) $request->validated('status'));

        $checkins->review(
            $checkin,
            $request->user(),
            $status,
            $request->validated('review_note'),
        );

        return back()->with('toast', [
            'type' => 'success',
            'title' => $status === CheckinVerificationStatus::Verified
                ? 'Bukti check-in terverifikasi'
                : 'Bukti check-in ditandai bermasalah',
            'message' => $status === CheckinVerificationStatus::Verified
                ? 'Status bukti foto penggunaan ruang telah diperbarui menjadi terverifikasi.'
                : 'Catatan tinjauan telah dikirim ke pengunggah bukti foto.',
        ]);
    }

    public function releaseBlock(ReleaseScheduleBlockRequest $request, RoomBlock $block, RoomCheckinService $checkins): RedirectResponse
    {
        $checkins->releaseScheduleBlock(
            $block,
            $request->user(),
            (string) $request->validated('reason'),
        );

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Ruang dibebaskan hari ini',
            'message' => 'Blok jadwal hari ini dinonaktifkan sehingga ruang tersedia untuk reservasi kelas lain.',
        ]);
    }

    private function date(Request $request): CarbonImmutable
    {
        $value = trim((string) $request->query('tanggal'));

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return CarbonImmutable::today();
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $value);

        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            return CarbonImmutable::today();
        }

        return $parsed->startOfDay();
    }
}
