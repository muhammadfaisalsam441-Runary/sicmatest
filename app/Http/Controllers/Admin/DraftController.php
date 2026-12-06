<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ScheduleSource;
use App\Enums\ScheduleVersionStatus;
use App\Enums\SessionMode;
use App\Exceptions\DomainException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PublishScheduleRequest;
use App\Http\Requests\Admin\UpdateSessionRequest;
use App\Models\Academic\ClassGroup;
use App\Models\Academic\Period;
use App\Models\Room\Room;
use App\Models\Scheduling\ScheduleSession;
use App\Models\Scheduling\ScheduleVersion;
use App\Services\Account\AuditLogger;
use App\Services\Scheduling\ScheduleDraftMetricsService;
use App\Services\Scheduling\ScheduleDraftService;
use App\Services\Scheduling\ScheduleExportService;
use App\Services\Scheduling\SchedulePublisher;
use App\Services\Scheduling\ScheduleValidator;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Draf jadwal: tinjau per kelas/dosen/ruang, ubah penempatan, periksa, dan tetapkan.
 */
class DraftController extends Controller
{
    /**
     * Buat draf revisi baru dari draf aktif atau jadwal resmi yang berlaku.
     */
    public function store(ScheduleDraftService $drafts): RedirectResponse
    {
        $period = Period::query()->active()->firstOrFail();
        $base = $period->resolveActiveDraft()
            ?? $period->scheduleVersions()->official()->latest('version_no')->first();

        if ($base === null) {
            if ($period->courseOfferings()->exists()) {
                $draft = $drafts->createFromOfferings($period, ScheduleSource::Manual);

                return to_route('admin.drafts.show', $draft)->with('toast', [
                    'type' => 'success',
                    'title' => "Draf v{$draft->version_no} dibuat",
                    'message' => "Dibuat dari {$draft->sessions()->count()} penawaran perkuliahan semester aktif.",
                ]);
            }

            return to_route('admin.imports.create')->with('toast', [
                'type' => 'info',
                'title' => 'Belum ada dasar jadwal untuk draf manual',
                'message' => 'Buat penawaran perkuliahan di Data Akademik atau impor file Excel/CSV terlebih dahulu.',
            ]);
        }

        $draft = $drafts->create($period, ScheduleSource::Manual, $base);

        return to_route('admin.drafts.show', $draft)->with('toast', [
            'type' => 'success',
            'title' => "Draf v{$draft->version_no} dibuat",
            'message' => "Disalin dari v{$base->version_no}. Jadwal resmi tetap berlaku sampai draf ditetapkan.",
        ]);
    }

    public function inspections(ScheduleDraftMetricsService $metrics, ScheduleValidator $validator): View
    {
        $period = Period::query()->active()->first();
        $activeDraftId = $period?->resolveActiveDraft()?->id;
        $versions = ($period?->scheduleVersions()
            ->whereIn('status', [ScheduleVersionStatus::Draft, ScheduleVersionStatus::Ready])
            ->with('basedOn')
            ->withCount(['sessions', 'issues' => fn ($query) => $query->whereNull('resolved_at')->where('severity', 'error')])
            ->latest('version_no')
            ->get() ?? collect())
            ->sort(fn (ScheduleVersion $a, ScheduleVersion $b): int => [($b->id === $activeDraftId ? 1 : 0), $b->version_no] <=> [($a->id === $activeDraftId ? 1 : 0), $a->version_no])
            ->values();

        $official = $period?->scheduleVersions()->official()->latest('version_no')->first();

        return view('admin.drafts.inspections', [
            'period' => $period,
            'official' => $official,
            'versions' => $versions,
            'activeDraftId' => $activeDraftId,
            'draftMetrics' => $metrics->summarizeMany($versions, $official),
            'reviewStatuses' => $validator->reviewStatusMany($versions),
        ]);
    }

    public function activate(Request $request, ScheduleVersion $version, ScheduleDraftService $drafts): RedirectResponse
    {
        $period = Period::query()->active()->first();
        abort_if($period === null || $version->period_id !== $period->id, 404);

        $drafts->activateDraft($version);

        $target = $request->input('redirect') === 'workspace' ? 'admin.scheduler.create' : 'admin.drafts.inspections';

        return to_route($target)->with('toast', [
            'type' => 'success',
            'title' => "Draf v{$version->version_no} dijadikan draf aktif",
            'message' => 'Draf ini sekarang menjadi dasar Susun Otomatis dan draf kerja utama. Jadwal resmi tidak berubah.',
        ]);
    }

    public function updateLabel(Request $request, ScheduleVersion $version, ScheduleDraftService $drafts): RedirectResponse
    {
        $period = Period::query()->active()->first();
        abort_if($period === null || $version->period_id !== $period->id, 404);

        $validated = $request->validate([
            'label' => ['nullable', 'string', 'max:120'],
        ]);

        $updated = $drafts->updateLabel($version, $validated['label'] ?? null);

        $target = $request->input('redirect') === 'inspections' ? 'admin.drafts.inspections' : 'admin.scheduler.create';

        return to_route($target)->with('toast', [
            'type' => 'success',
            'title' => $updated->label !== null
                ? "Label draf v{$updated->version_no} disimpan"
                : "Label draf v{$updated->version_no} dihapus",
            'message' => $updated->label !== null ? "Label skenario: {$updated->label}." : null,
        ]);
    }

    public function archive(Request $request, ScheduleVersion $version, ScheduleDraftService $drafts): RedirectResponse
    {
        $period = Period::query()->active()->first();
        abort_if($period === null || $version->period_id !== $period->id, 404);

        $drafts->archiveDraft($version);

        $target = $request->input('redirect') === 'inspections' ? 'admin.drafts.inspections' : 'admin.scheduler.create';

        return to_route($target)->with('toast', [
            'type' => 'success',
            'title' => "Draf v{$version->version_no} diarsipkan",
            'message' => 'Draf dipindahkan ke arsip dan tidak lagi tampil di daftar kerja.',
        ]);
    }

    public function restore(Request $request, ScheduleVersion $version, ScheduleDraftService $drafts): RedirectResponse
    {
        $period = Period::query()->active()->first();
        abort_if($period === null || $version->period_id !== $period->id, 404);

        $drafts->restoreDraft($version);

        $target = $request->input('redirect') === 'inspections' ? 'admin.drafts.inspections' : 'admin.scheduler.create';

        return to_route($target)->with('toast', [
            'type' => 'success',
            'title' => "Draf v{$version->version_no} dipulihkan",
            'message' => 'Draf kembali tersedia di daftar kerja dan dapat digunakan kembali.',
        ]);
    }

    public function show(Request $request, ScheduleVersion $version, ScheduleDraftService $drafts, ScheduleValidator $validator): View
    {
        $version->load(['period', 'basedOn', 'publisher']);
        [$view, $sessions, $groups] = $this->review($request, $version);

        $issues = $version->issues()->whereNull('resolved_at')->orderBy('severity')->get();
        $problemSessionIds = $issues->where('severity.value', 'error')->flatMap->session_ids->unique();

        $editing = $request->integer('sesi') ? $sessions->firstWhere('id', $request->integer('sesi')) : null;

        $inspection = $request->routeIs('admin.drafts.inspect');
        $filteredIssues = $issues
            ->when(in_array($request->query('tingkat'), ['error', 'warning'], true), fn ($rows) => $rows->filter(fn ($issue) => $issue->severity->value === $request->query('tingkat')))
            ->when($request->filled('jenis'), fn ($rows) => $rows->where('code', $request->query('jenis')));

        $isDraft = in_array($version->status, [ScheduleVersionStatus::Draft, ScheduleVersionStatus::Ready], true);
        $canEditSession = $isDraft && $editing !== null && ! $editing->is_locked;

        return view($inspection ? 'admin.drafts.inspection' : 'admin.drafts.show', [
            'version' => $version,
            'isDraft' => $isDraft,
            'view' => $view,
            'sessions' => $sessions,
            'groups' => $groups,
            'issues' => $issues,
            'filteredIssues' => $filteredIssues,
            'reviewStatus' => $validator->reviewStatus($version),
            'problemSessionIds' => $problemSessionIds,
            'editing' => $editing,
            'alternatives' => $canEditSession ? $drafts->alternativeRooms($editing) : collect(),
            'mergeCandidates' => $canEditSession ? $drafts->mergeCandidates($editing) : collect(),
            'attachableClasses' => $canEditSession
                ? ClassGroup::query()
                    ->where('is_active', true)
                    ->whereNotIn('id', $editing->participants->modelKeys())
                    ->orderedForSelection()
                    ->get()
                : collect(),
            'rooms' => Room::query()->where('is_active', true)->get()->sortBy('name', SORT_NATURAL)->pluck('name', 'id'),
            'counts' => [
                'total' => $sessions->count(),
                'timed' => $sessions->filter(fn ($session) => $session->mode !== SessionMode::Unscheduled && $session->day_of_week !== null && $session->start_minute !== null && $session->end_minute !== null)->count(),
                'online' => $sessions->where('mode', SessionMode::Online)->count(),
                'unscheduled' => $sessions->where('mode', SessionMode::Unscheduled)->count(),
                'locked' => $sessions->where('is_locked', true)->count(),
            ],
        ]);
    }

    public function excel(Request $request, ScheduleVersion $version, ScheduleExportService $exports): StreamedResponse
    {
        [$view, $sessions, $groups] = $this->review($request, $version);
        $version->load(['period.timeSlots']);
        $rows = $exports->flatRows($version, $view, $groups);

        $obLevel = ob_get_level();
        ob_start();
        try {
            $exports->writeExcel($version, $view, $rows);
            $content = ob_get_clean();
        } catch (Throwable $exception) {
            if (ob_get_level() > $obLevel) {
                ob_end_clean();
            }

            throw $exception;
        }

        if ($content === false) {
            throw new RuntimeException('Gagal menyiapkan file Excel jadwal.');
        }

        return response()->streamDownload(
            static function () use ($content): void {
                echo $content;
            },
            $exports->filename($version, $view, 'xlsx'),
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    public function pdf(Request $request, ScheduleVersion $version, ScheduleExportService $exports): StreamedResponse
    {
        [$view, $sessions, $groups] = $this->review($request, $version);
        $version->load(['period.timeSlots']);
        $rows = $exports->flatRows($version, $view, $groups);
        $pdf = $exports->renderTablePdf($version, $view, $rows);

        return response()->streamDownload(
            static function () use ($pdf): void {
                echo $pdf;
            },
            $exports->filename($version, $view, 'pdf'),
            ['Content-Type' => 'application/pdf'],
        );
    }

    /**
     * @return array{string, Collection<int, ScheduleSession>, Collection<string, Collection<int, ScheduleSession>>}
     */
    private function review(Request $request, ScheduleVersion $version): array
    {
        $view = $request->query('tinjau');
        $view = is_string($view) && isset(ScheduleExportService::GROUP_LABELS[$view]) ? $view : 'kelas';

        $day = $request->integer('hari') ?: null;
        $prodi = trim((string) $request->query('prodi'));
        $cohortYear = $request->integer('angkatan') ?: null;
        $classGroupId = $request->integer('kelas') ?: null;
        $lecturerId = $request->integer('dosen') ?: null;
        $roomId = $request->integer('ruang') ?: null;
        $keyword = trim((string) $request->query('q'));

        if (($prodi !== '' || $cohortYear !== null) && $classGroupId !== null) {
            $classMatchesScope = ClassGroup::query()
                ->whereKey($classGroupId)
                ->when($prodi !== '', fn ($query) => $query->whereStudyProgramMatches($prodi))
                ->when($cohortYear !== null, fn ($query) => $query->where('cohort_year', $cohortYear))
                ->exists();

            if (! $classMatchesScope) {
                $classGroupId = null;
            }
        }

        $sessions = $version->sessions()
            ->with(['room', 'participants', 'lecturers', 'courseOffering.course'])
            ->orderByRaw('day_of_week is null')
            ->orderBy('day_of_week')
            ->orderBy('start_minute')
            ->orderBy('id')
            ->when($day, fn ($query, $day) => $query->where('day_of_week', $day))
            ->when($prodi !== '', fn ($query) => $query->whereHas('participants', fn ($q) => $q->whereStudyProgramMatches($prodi)))
            ->when($cohortYear, fn ($query, $year) => $query->whereHas('participants', fn ($q) => $q->where('cohort_year', $year)))
            ->when($classGroupId, fn ($query, $id) => $query->whereHas('participants', fn ($q) => $q->whereKey($id)))
            ->when($lecturerId, fn ($query, $id) => $query->whereHas('lecturers', fn ($q) => $q->whereKey($id)))
            ->when($roomId, fn ($query, $id) => $query->where('room_id', $id))
            ->when($keyword !== '', fn ($query) => $query->where(fn ($q) => $q->where('title', 'like', "%{$keyword}%")
                ->orWhereHas('participants', fn ($q) => $q->where('name', 'like', "%{$keyword}%"))
                ->orWhereHas('lecturers', fn ($q) => $q->where('name', 'like', "%{$keyword}%"))
                ->orWhereHas('room', fn ($q) => $q->where('name', 'like', "%{$keyword}%"))))
            ->get();

        $normalizedProdi = $prodi !== '' ? ClassGroup::normalizedProgram($prodi) : null;
        $prodiLower = mb_strtolower($prodi);

        $groups = match ($view) {
            'dosen' => $sessions->flatMap(function (ScheduleSession $session) use ($lecturerId) {
                $matchedLecturers = $lecturerId !== null
                    ? $session->lecturers->where('id', $lecturerId)
                    : $session->lecturers;

                return collect($matchedLecturers->pluck('name')->all() ?: ['Tanpa dosen'])
                    ->map(fn (string $name): array => [$name, $session]);
            })->groupBy(0)->map(fn ($rows) => $rows->pluck(1))->sortKeys(),
            'ruang' => $sessions->groupBy(fn (ScheduleSession $session): string => match ($session->mode) {
                SessionMode::Online => 'Online',
                SessionMode::Unscheduled => 'Belum terjadwal',
                default => $session->room?->name ?? 'Tanpa ruang',
            })->sortKeys(SORT_NATURAL),
            default => $sessions->flatMap(function (ScheduleSession $session) use ($classGroupId, $prodi, $normalizedProdi, $prodiLower, $cohortYear) {
                $matchedParticipants = $session->participants;

                if ($classGroupId !== null) {
                    $matchedParticipants = $matchedParticipants->where('id', $classGroupId);
                } else {
                    if ($prodi !== '') {
                        $matchedParticipants = $matchedParticipants->filter(function (ClassGroup $group) use ($normalizedProdi, $prodiLower): bool {
                            if ($normalizedProdi !== null && ClassGroup::normalizedProgram($group->study_program) === $normalizedProdi) {
                                return true;
                            }

                            return str_contains(mb_strtolower((string) $group->study_program), $prodiLower);
                        });
                    }

                    if ($cohortYear !== null) {
                        $matchedParticipants = $matchedParticipants->where('cohort_year', $cohortYear);
                    }
                }

                return collect($matchedParticipants->pluck('name')->all() ?: ['Tanpa kelas'])
                    ->map(fn (string $name): array => [$name, $session]);
            })->groupBy(0)->map(fn ($rows) => $rows->pluck(1))->sortKeys(SORT_NATURAL),
        };

        return [$view, $sessions, $groups];
    }

    public function updateSession(UpdateSessionRequest $request, ScheduleVersion $version, ScheduleSession $session, ScheduleDraftService $drafts): RedirectResponse
    {
        $drafts->updateSession($session, $request->placement(), $request->validated('note'));

        return to_route('admin.drafts.show', [$version, 'tinjau' => $request->query('tinjau', 'kelas')])->with('toast', [
            'type' => 'success',
            'title' => 'Perubahan masuk ke draf v'.$version->version_no,
            'message' => 'Jadwal resmi tidak berubah sampai draf ditetapkan.',
        ]);
    }

    public function toggleLock(ScheduleVersion $version, ScheduleSession $session, ScheduleDraftService $drafts): RedirectResponse
    {
        $session = $drafts->toggleLock($session);

        return back()->with('toast', ['type' => 'success', 'title' => $session->is_locked ? 'Sesi dikunci' : 'Kunci sesi dibuka']);
    }

    public function mergeSession(Request $request, ScheduleVersion $version, ScheduleSession $session, ScheduleDraftService $drafts): RedirectResponse
    {
        $validated = $request->validate([
            'target_session_id' => ['required', 'integer', 'exists:schedule_sessions,id'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $target = $version->sessions()->whereKey((int) $validated['target_session_id'])->firstOrFail();

        try {
            $merged = $drafts->mergeSessions($session, $target, $validated['note'] ?? null);
        } catch (DomainException $exception) {
            return $this->domainErrorRedirect($exception);
        }

        $routeName = $request->input('redirect') === 'inspect' ? 'admin.drafts.inspect' : 'admin.drafts.show';
        $params = $routeName === 'admin.drafts.inspect'
            ? [$version, 'tinjau' => $request->query('tinjau', 'kelas')]
            : [$version, 'tinjau' => $request->query('tinjau', 'kelas'), 'sesi' => $merged->id];

        return to_route($routeName, $params)->with('toast', [
            'type' => 'success',
            'title' => 'Sesi digabung ke draf v'.$version->version_no,
            'message' => 'Peserta sekarang: '.$merged->participants->pluck('name')->implode(' + ').'.',
        ]);
    }

    public function attachParticipant(Request $request, ScheduleVersion $version, ScheduleSession $session, ScheduleDraftService $drafts): RedirectResponse
    {
        $validated = $request->validate([
            'class_group_id' => ['required', 'integer', 'exists:class_groups,id'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $participant = ClassGroup::query()->findOrFail((int) $validated['class_group_id']);

        try {
            $updated = $drafts->attachParticipant($session, $participant, $validated['note'] ?? null);
        } catch (DomainException $exception) {
            return $this->domainErrorRedirect($exception);
        }

        return to_route('admin.drafts.show', [$version, 'tinjau' => $request->query('tinjau', 'kelas'), 'sesi' => $updated->id])->with('toast', [
            'type' => 'success',
            'title' => "{$participant->name} ditambahkan ke sesi",
            'message' => 'Peserta sekarang: '.$updated->participants->pluck('name')->implode(' + ').'.',
        ]);
    }

    public function splitSession(Request $request, ScheduleVersion $version, ScheduleSession $session, ScheduleDraftService $drafts): RedirectResponse
    {
        $validated = $request->validate([
            'class_group_id' => ['required', 'integer', 'exists:class_groups,id'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $participant = ClassGroup::query()->findOrFail((int) $validated['class_group_id']);

        try {
            $created = $drafts->splitParticipant($session, $participant, $validated['note'] ?? null);
        } catch (DomainException $exception) {
            return $this->domainErrorRedirect($exception);
        }

        return to_route('admin.drafts.show', [$version, 'tinjau' => $request->query('tinjau', 'kelas'), 'sesi' => $session->id])->with('toast', [
            'type' => 'success',
            'title' => "{$participant->name} dipisah dari sesi",
            'message' => $created !== null
                ? 'Sesi belum terjadwal baru dibuat untuk kelas yang dipisah.'
                : 'Kelas tersebut sudah memiliki sesi lain dengan mata kuliah yang sama.',
        ]);
    }

    private function domainErrorRedirect(DomainException $exception): RedirectResponse
    {
        return back()
            ->with('error', $exception->getMessage())
            ->with('error_code', $exception->errorCode)
            ->with('toast', [
                'type' => 'error',
                'title' => 'Aksi tidak dapat diproses',
                'message' => $exception->getMessage(),
            ]);
    }

    public function validateDraft(ScheduleVersion $version, ScheduleValidator $validator): RedirectResponse
    {
        if (! in_array($version->status, [ScheduleVersionStatus::Draft, ScheduleVersionStatus::Ready], true)) {
            return back()->with('toast', [
                'type' => 'error',
                'title' => 'Pemeriksaan ulang hanya dapat dilakukan pada draf.',
            ]);
        }

        $blocking = $this->revalidateDraft($version, $validator);

        return to_route('admin.drafts.inspect', $version)->with('toast', [
            'type' => $blocking > 0 ? 'error' : 'success',
            'title' => $blocking > 0 ? "Selesaikan {$blocking} masalah wajib dulu." : 'Tidak ada masalah wajib',
            'message' => $blocking > 0 ? null : 'Draf siap ditetapkan oleh admin yang berwenang.',
        ]);
    }

    /**
     * Izinkan atau batalkan toleransi bentrok ruang/dosen dan batas SKS khusus untuk draf ini.
     */
    public function toggleTolerance(ScheduleVersion $version, ScheduleValidator $validator, AuditLogger $audit): RedirectResponse
    {
        if (! in_array($version->status, [ScheduleVersionStatus::Draft, ScheduleVersionStatus::Ready], true)) {
            return back()->with('toast', [
                'type' => 'error',
                'title' => 'Toleransi hanya dapat diubah pada draf.',
            ]);
        }

        $previous = (bool) $version->allow_conflicts;
        $enabled = ! $previous;

        $version->forceFill(['allow_conflicts' => $enabled])->save();
        $audit->log('schedule.tolerance_updated', $version, ['allow_conflicts' => $previous], ['allow_conflicts' => $enabled]);

        $blocking = $this->revalidateDraft($version->fresh(), $validator);

        return to_route('admin.drafts.inspect', $version)->with('toast', [
            'type' => $blocking > 0 ? 'info' : 'success',
            'title' => $enabled ? 'Toleransi diaktifkan untuk draf ini' : 'Toleransi draf dinonaktifkan',
            'message' => $enabled
                ? ($blocking > 0 ? "Masih tersisa {$blocking} masalah wajib lain yang harus diselesaikan." : 'Bentrok ruang/dosen dan kelebihan SKS diturunkan ke peringatan agar draf dapat ditetapkan.')
                : "Pemeriksaan kembali ketat ({$blocking} masalah wajib).",
        ]);
    }

    private function revalidateDraft(ScheduleVersion $version, ScheduleValidator $validator): int
    {
        $today = now()->startOfDay();
        $effectiveFrom = $version->effective_from
            ? CarbonImmutable::parse($version->effective_from->toDateString())->max($today)
            : $today;

        if ($version->period?->start_date) {
            $effectiveFrom = $effectiveFrom->max(CarbonImmutable::parse($version->period->start_date->toDateString()));
        }

        if ($version->effective_from?->toDateString() !== $effectiveFrom->toDateString()) {
            $version->update(['effective_from' => $effectiveFrom->toDateString()]);
        }

        $issues = $validator->validate($version);

        return $issues->where('severity.value', 'error')->count();
    }

    public function publish(PublishScheduleRequest $request, ScheduleVersion $version, SchedulePublisher $publisher): RedirectResponse
    {
        $publisher->publish(
            $version,
            $request->user(),
            CarbonImmutable::parse($request->validated('effective_from')),
            (int) $request->validated('lock_version'),
            $request->validated('note'),
        );

        return to_route('admin.drafts.published', $version);
    }

    public function published(ScheduleVersion $version): View
    {
        abort_unless($version->status === ScheduleVersionStatus::Official, 404);

        return view('admin.drafts.published', [
            'version' => $version->load(['period', 'publisher', 'basedOn']),
            'sessionCount' => $version->sessions()->count(),
            'blockCount' => $version->roomBlocks()->where('is_active', true)->count(),
        ]);
    }
}
