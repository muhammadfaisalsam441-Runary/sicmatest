<?php

namespace App\Http\Controllers\Admin;

use App\Enums\CalendarExceptionType;
use App\Enums\ScheduleVersionStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CalendarExceptionRequest;
use App\Http\Requests\Admin\ClassGroupRequest;
use App\Http\Requests\Admin\CourseRequest;
use App\Http\Requests\Admin\ImportCalendarRequest;
use App\Http\Requests\Admin\OfferingRequest;
use App\Http\Requests\Admin\PeriodRequest;
use App\Http\Requests\Admin\StorePeriodRequest;
use App\Http\Requests\Admin\TimeSlotsRequest;
use App\Models\Academic\CalendarException;
use App\Models\Academic\ClassGroup;
use App\Models\Academic\Course;
use App\Models\Academic\CourseOffering;
use App\Models\Academic\Period;
use App\Models\Scheduling\Import;
use App\Services\Academic\AcademicCalendarSpreadsheetService;
use App\Services\Academic\OfferingGeneratorService;
use App\Services\Account\AuditLogger;
use App\Services\Scheduling\ScheduleBlockBuilder;
use App\Services\Scheduling\ScheduleExportService;
use App\Support\AvailabilityCache;
use Carbon\CarbonPeriod;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Data Akademik: Semester & Kalender, Mata Kuliah, Kelas, Penawaran Kuliah, dan Aturan (slot jam).
 */
class AcademicController extends Controller
{
    /**
     * @var array<string, string>
     */
    public const TABS = ['semester' => 'Semester & kalender', 'kelas' => 'Kelas', 'mata-kuliah' => 'Mata kuliah', 'penawaran' => 'Penawaran perkuliahan', 'aturan' => 'Aturan penjadwalan'];

    public function __construct(private AuditLogger $audit) {}

    public function index(Request $request, OfferingGeneratorService $offeringGenerator): View
    {
        $tab = array_key_exists((string) $request->query('tab'), self::TABS) ? (string) $request->query('tab') : 'semester';
        $period = Period::query()->active()->with(['calendarExceptions' => fn ($query) => $query->orderBy('date'), 'timeSlots' => fn ($query) => $query->orderBy('start_minute')])->first();

        $allPeriods = in_array($tab, ['semester', 'penawaran'], true)
            ? Period::query()
                ->withCount(['courseOfferings', 'calendarExceptions', 'scheduleVersions'])
                ->orderByDesc('start_date')
                ->orderByDesc('id')
                ->get()
            : collect();
        $periodImportCounts = $tab === 'semester'
            ? Import::query()
                ->selectRaw('period_id, count(*) as cnt')
                ->groupBy('period_id')
                ->pluck('cnt', 'period_id')
                ->map(fn ($count): int => (int) $count)
                ->all()
            : [];
        $sourcePeriods = $tab === 'penawaran' && $period
            ? Period::query()->whereKeyNot($period->id)->withCount('courseOfferings')->orderByDesc('start_date')->orderByDesc('id')->get()
            : collect();

        $classGroups = $tab === 'kelas' ? ClassGroup::query()->withCount('scheduleSessions')->orderBy('cohort_year', 'desc')->orderBy('name')->get() : collect();
        $courses = $tab === 'mata-kuliah'
            ? Course::query()
                ->withCount([
                    'offerings',
                    'offerings as active_offerings_count' => fn ($query) => $query->where('period_id', $period?->id ?? 0),
                ])
                ->orderBy('code')
                ->get()
            : collect();
        $offerings = $tab === 'penawaran' && $period
            ? $period->courseOfferings()
                ->with(['course', 'classGroup', 'teachingAssignments.lecturer', 'scheduleSessions'])
                ->get()
                ->sortBy([
                    ['classGroup.cohort_year', 'desc'],
                    ['classGroup.name', 'asc'],
                    ['course.name', 'asc'],
                ])
                ->values()
            : collect();

        $allCourses = in_array($tab, ['penawaran'], true)
            ? Course::query()->orderBy('semester')->orderBy('code')->get()
            : collect();
        $activeClasses = in_array($tab, ['penawaran'], true)
            ? ClassGroup::query()->where('is_active', true)->orderedForSelection()->get()
            : collect();

        $offeringStats = [
            'total' => $offerings->count(),
            'total_sks' => (int) $offerings->sum(fn ($o) => (int) ($o->course->sks ?? 0)),
            'assigned' => $offerings->filter(fn ($o) => $o->teachingAssignments->isNotEmpty())->count(),
            'unassigned' => $offerings->filter(fn ($o) => $o->teachingAssignments->isEmpty())->count(),
            'scheduled' => $offerings->filter(fn ($o) => $o->scheduleSessions->isNotEmpty())->count(),
        ];
        $offeringPrograms = $offerings->pluck('classGroup.study_program')
            ->filter()
            ->map(fn (?string $program): string => ClassGroup::shortProgram($program))
            ->unique()
            ->sort()
            ->values();
        $offeringCohorts = $offerings->pluck('classGroup.cohort_year')->filter()->unique()->sortDesc()->values();
        $offeringClasses = $offerings->pluck('classGroup')->filter()->unique('id')->sortBy('name')->values();
        $offeringSksList = $offerings->pluck('course.sks')->filter()->unique()->sort()->values();
        $offeringSemesters = $offerings->pluck('course.semester')->filter()->unique()->sort()->values();

        $activeClassGroups = $classGroups->where('is_active', true);
        $classStats = [
            'total' => $classGroups->count(),
            'needs_attention' => $activeClassGroups->filter(fn (ClassGroup $c): bool => $c->student_count === null || (int) $c->student_count <= 0)->count(),
            'complete' => $activeClassGroups->filter(fn (ClassGroup $c): bool => $c->student_count !== null && (int) $c->student_count > 0)->count(),
            'inactive' => $classGroups->where('is_active', false)->count(),
        ];
        $distinctPrograms = $classGroups->pluck('study_program')
            ->filter()
            ->map(fn (?string $program): string => ClassGroup::shortProgram($program))
            ->unique()
            ->sort()
            ->values();
        $distinctCohorts = $classGroups->pluck('cohort_year')->filter()->unique()->sortDesc()->values();
        $classesPayload = $classGroups->mapWithKeys(fn (ClassGroup $c) => [$c->id => [
            'id' => $c->id,
            'name' => $c->name,
            'code' => $c->code,
            'study_program' => $c->study_program,
            'short_program' => ClassGroup::shortProgram($c->study_program),
            'cohort_year' => $c->cohort_year,
            'student_count' => $c->student_count,
            'track' => $c->isRepeat() ? 'repeat' : $c->courseTrack(),
            'is_active' => (bool) $c->is_active,
        ]])->all();

        return view('admin.academic.index', [
            'tab' => $tab,
            'period' => $period,
            'allPeriods' => $allPeriods,
            'periodImportCounts' => $periodImportCounts,
            'nextPeriodSuggestion' => $period?->nextTermSuggestion(),
            'sourcePeriods' => $sourcePeriods,
            'autoOfferingPreview' => $tab === 'penawaran' && $period ? $offeringGenerator->previewFromCurriculum($period, true) : null,
            'autoOfferingPreviewWithoutElectives' => $tab === 'penawaran' && $period ? $offeringGenerator->previewFromCurriculum($period, false) : null,
            'classGroups' => $classGroups,
            'classStats' => $classStats,
            'distinctPrograms' => $distinctPrograms,
            'distinctCohorts' => $distinctCohorts,
            'classesPayload' => $classesPayload,
            'courses' => $courses,
            'offerings' => $offerings,
            'offeringStats' => $offeringStats,
            'offeringPrograms' => $offeringPrograms,
            'offeringCohorts' => $offeringCohorts,
            'offeringClasses' => $offeringClasses,
            'offeringSksList' => $offeringSksList,
            'offeringSemesters' => $offeringSemesters,
            'activeClassesList' => $activeClasses,
            'allCoursesList' => $allCourses,
            'courseOptions' => $allCourses->mapWithKeys(fn (Course $course) => [$course->id => "{$course->code} • {$course->name}"]),
            'classOptions' => $activeClasses->pluck('name', 'id'),
        ]);
    }

    public function storePeriod(StorePeriodRequest $request, OfferingGeneratorService $offeringGenerator): RedirectResponse
    {
        $data = $request->validated();
        $copySlots = $request->boolean('copy_time_slots', true);
        $copyLoadTargets = $request->boolean('copy_load_targets', true);
        $autoGenerate = $request->boolean('auto_generate_offerings', true);
        $activateNow = $request->boolean('activate_now', true);

        $previousPeriod = Period::query()->active()->with('timeSlots')->first()
            ?? Period::query()->with('timeSlots')->latest('start_date')->latest('id')->first();

        $copiedTargets = 0;

        $newPeriod = DB::transaction(function () use ($data, $copySlots, $copyLoadTargets, $activateNow, $previousPeriod, &$copiedTargets): Period {
            if ($activateNow) {
                Period::query()->where('is_active', true)->update(['is_active' => false]);
            }

            $created = Period::create([
                'name' => $data['name'],
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
                'timezone' => 'Asia/Makassar',
                'uts_start' => $data['uts_start'] ?? null,
                'uts_end' => $data['uts_end'] ?? null,
                'uas_start' => $data['uas_start'] ?? null,
                'uas_end' => $data['uas_end'] ?? null,
                'is_active' => $activateNow,
            ]);

            $slots = $copySlots && $previousPeriod !== null && $previousPeriod->timeSlots->isNotEmpty()
                ? $previousPeriod->timeSlots->sortBy('start_minute')->map(fn ($slot): array => [
                    'label' => $slot->label,
                    'start_minute' => $slot->start_minute,
                    'end_minute' => $slot->end_minute,
                ])->values()->all()
                : ScheduleExportService::DEFAULT_SLOTS;

            foreach ($slots as $slot) {
                $created->timeSlots()->create($slot);
            }

            if ($copyLoadTargets) {
                $copiedTargets = $created->copyLoadTargetsFrom($previousPeriod);
            }

            return $created;
        });

        $generated = ['created' => 0, 'classes_covered' => 0];
        if ($autoGenerate) {
            $generated = $offeringGenerator->generateFromCurriculum($newPeriod);
        }

        $this->audit->log('period.created', $newPeriod, null, [
            'name' => $newPeriod->name,
            'is_active' => $newPeriod->is_active,
            'auto_generated_offerings' => $generated['created'],
            'copied_load_targets' => $copiedTargets,
        ]);
        AvailabilityCache::bust();

        $parts = [];
        if ($generated['created'] > 0) {
            $parts[] = "{$generated['created']} penawaran perkuliahan otomatis dibuat untuk {$generated['classes_covered']} kelas";
        }
        if ($copiedTargets > 0) {
            $parts[] = "{$copiedTargets} target SKS dosen disalin dari semester sebelumnya";
        }
        $message = $parts !== []
            ? implode(' · ', $parts).'.'
            : 'Kalender semester dan slot jam berhasil disiapkan.';

        return to_route('admin.academic.index', ['tab' => $activateNow && $autoGenerate && $generated['created'] > 0 ? 'penawaran' : 'semester'])->with('toast', [
            'type' => 'success',
            'title' => "Semester {$newPeriod->name} dibuka",
            'message' => $message,
        ]);
    }

    public function activatePeriod(Period $period): RedirectResponse
    {
        DB::transaction(function () use ($period): void {
            Period::query()->whereKeyNot($period->id)->update(['is_active' => false]);
            $period->forceFill(['is_active' => true])->save();
        });

        $this->audit->log('period.activated', $period, null, ['name' => $period->name]);
        AvailabilityCache::bust();

        return to_route('admin.academic.index', ['tab' => 'semester'])->with('toast', [
            'type' => 'success',
            'title' => "Semester aktif diganti ke {$period->name}",
        ]);
    }

    public function updatePeriod(PeriodRequest $request, Period $period): RedirectResponse
    {
        $before = $period->only(array_keys($request->validated()));
        $period->update($request->validated());

        if ($period->start_date !== null && $period->end_date !== null) {
            $alignedEffectiveFrom = now()->startOfDay()->max($period->start_date)->min($period->end_date)->toDateString();

            $period->scheduleVersions()
                ->whereIn('status', [ScheduleVersionStatus::Draft, ScheduleVersionStatus::Ready])
                ->where(fn ($query) => $query
                    ->whereDate('effective_from', '<', $period->start_date->toDateString())
                    ->orWhereDate('effective_from', '>', $period->end_date->toDateString()))
                ->update(['effective_from' => $alignedEffectiveFrom]);
        }

        $official = $period->scheduleVersions()->where('status', ScheduleVersionStatus::Official)->first();
        if ($official) {
            app(ScheduleBlockBuilder::class)->rebuild($official);
        }

        $this->audit->log('period.updated', $period, $before, $period->only(array_keys($request->validated())));
        AvailabilityCache::bust();

        return back()->with('toast', ['type' => 'success', 'title' => 'Kalender semester disimpan']);
    }

    public function destroyPeriod(Period $period): RedirectResponse
    {
        if ($period->is_active) {
            return back()->with('error', 'Semester yang sedang aktif tidak dapat dihapus. Aktifkan semester lain terlebih dahulu.');
        }

        if ($period->scheduleVersions()->exists() || Import::query()->where('period_id', $period->id)->exists()) {
            return back()->with('error', "Semester {$period->name} sudah memiliki jadwal atau riwayat impor sehingga tidak dapat dihapus.");
        }

        $name = $period->name;
        $snapshot = $period->only(['id', 'name', 'start_date', 'end_date']);

        DB::transaction(function () use ($period): void {
            $period->courseOfferings()->delete();
            $period->delete();
        });

        $this->audit->log('period.deleted', $period, $snapshot);
        AvailabilityCache::bust();

        return to_route('admin.academic.index', ['tab' => 'semester'])->with('toast', [
            'type' => 'success',
            'title' => "Semester {$name} dihapus",
        ]);
    }

    public function exportCalendar(Request $request, AcademicCalendarSpreadsheetService $spreadsheet): StreamedResponse
    {
        $target = $request->filled('period_id')
            ? Period::query()->findOrFail((int) $request->query('period_id'))
            : null;

        return $spreadsheet->export($target);
    }

    public function downloadCalendarTemplate(AcademicCalendarSpreadsheetService $spreadsheet): StreamedResponse
    {
        return $spreadsheet->template(Period::query()->active()->first());
    }

    public function importCalendar(ImportCalendarRequest $request, AcademicCalendarSpreadsheetService $spreadsheet): RedirectResponse
    {
        $result = $spreadsheet->import($request->file('file'), Period::query()->active()->first());

        $periodsChanged = $result['periods_created'] + $result['periods_updated'];
        $exceptionsChanged = $result['exceptions_created'] + $result['exceptions_updated'];

        $auditTarget = Period::query()->active()->first()
            ?? ($result['affected_period_ids'] !== []
                ? Period::query()->whereIn('id', $result['affected_period_ids'])->first()
                : null)
            ?? Period::query()->latest('id')->first();

        if ($auditTarget !== null) {
            $this->audit->log('calendar.imported', $auditTarget, null, [
                'periods_created' => $result['periods_created'],
                'periods_updated' => $result['periods_updated'],
                'exceptions_created' => $result['exceptions_created'],
                'exceptions_updated' => $result['exceptions_updated'],
                'skipped' => $result['skipped'],
                'errors_count' => count($result['errors']),
            ]);
        }

        if ($periodsChanged === 0 && $exceptionsChanged === 0) {
            if ($result['errors'] !== []) {
                return back()->with('error', $result['errors'][0]);
            }

            return back()->with('toast', [
                'type' => 'warning',
                'title' => 'Tidak ada perubahan kalender yang diimpor',
                'message' => 'Pastikan berkas mengikuti templat dan memiliki baris baru atau berbeda.',
            ]);
        }

        $summary = "{$periodsChanged} semester dan {$exceptionsChanged} hari libur berhasil diproses.";
        if ($result['errors'] !== []) {
            $summary .= ' ('.count($result['errors']).' baris dilewati: '.$result['errors'][0].')';
        }

        return to_route('admin.academic.index', ['tab' => 'semester'])->with('toast', [
            'type' => 'success',
            'title' => 'Impor kalender selesai',
            'message' => $summary,
        ]);
    }

    public function storeException(CalendarExceptionRequest $request, Period $period): RedirectResponse
    {
        $dates = CarbonPeriod::create($request->validated('date'), $request->validated('until') ?? $request->validated('date'));
        $added = 0;

        foreach ($dates as $date) {
            $exception = $period->calendarExceptions()->firstOrCreate(
                ['date' => $date->toDateString()],
                ['type' => CalendarExceptionType::from($request->validated('type')), 'note' => $request->validated('note')],
            );
            $added += (int) $exception->wasRecentlyCreated;
        }

        $official = $period->scheduleVersions()->where('status', ScheduleVersionStatus::Official)->first();
        if ($official) {
            app(ScheduleBlockBuilder::class)->rebuild($official);
        }

        $this->audit->log('calendar_exception.created', $period, null, $request->validated());
        AvailabilityCache::bust();

        if ($added === 0) {
            return back()->with('toast', [
                'type' => 'warning',
                'title' => 'Tidak ada tanggal baru yang ditambahkan',
                'message' => 'Seluruh tanggal yang dipilih sudah tercatat sebelumnya.',
            ]);
        }

        return back()->with('toast', ['type' => 'success', 'title' => "{$added} tanggal ditambahkan", 'message' => 'Jadwal resmi pada tanggal libur telah disinkronkan.']);
    }

    public function updateException(Request $request, CalendarException $exception): RedirectResponse
    {
        $validated = $request->validate([
            'date' => [
                'required',
                'date',
                Rule::unique('calendar_exceptions', 'date')
                    ->where('period_id', $exception->period_id)
                    ->ignore($exception->id),
            ],
            'type' => ['required', Rule::enum(CalendarExceptionType::class)],
            'note' => ['nullable', 'string', 'max:120'],
        ], [], [
            'date' => 'tanggal',
            'type' => 'jenis',
            'note' => 'keterangan',
        ]);

        $before = $exception->only(['date', 'type', 'note']);
        $exception->update([
            'date' => $validated['date'],
            'type' => CalendarExceptionType::from($validated['type']),
            'note' => isset($validated['note']) && trim((string) $validated['note']) !== '' ? trim((string) $validated['note']) : null,
        ]);

        $period = $exception->period;
        if ($period) {
            $official = $period->scheduleVersions()->where('status', ScheduleVersionStatus::Official)->first();
            if ($official) {
                app(ScheduleBlockBuilder::class)->rebuild($official);
            }
        }

        $this->audit->log('calendar_exception.updated', $exception, $before, $validated);
        AvailabilityCache::bust();

        return back()->with('toast', ['type' => 'success', 'title' => 'Hari libur diperbarui']);
    }

    public function destroyException(CalendarException $exception): RedirectResponse
    {
        $period = $exception->period;
        $this->audit->log('calendar_exception.deleted', $exception, $exception->only(['date', 'type', 'note']));
        $exception->delete();

        if ($period) {
            $official = $period->scheduleVersions()->where('status', ScheduleVersionStatus::Official)->first();
            if ($official) {
                app(ScheduleBlockBuilder::class)->rebuild($official);
            }
        }
        AvailabilityCache::bust();

        return back()->with('toast', ['type' => 'success', 'title' => 'Hari libur dihapus']);
    }

    public function updateSlots(TimeSlotsRequest $request, Period $period): RedirectResponse
    {
        foreach ($request->validated('slots') as $id => $slot) {
            [$startHour, $startMinute] = array_map('intval', explode(':', $slot['start']));
            [$endHour, $endMinute] = array_map('intval', explode(':', $slot['end']));

            $period->timeSlots()->whereKey($id)->update([
                'start_minute' => $startHour * 60 + $startMinute,
                'end_minute' => $endHour * 60 + $endMinute,
            ]);
        }

        $this->audit->log('time_slots.updated', $period, null, $request->validated('slots'));

        return back()->with('toast', ['type' => 'success', 'title' => 'Slot jam disimpan', 'message' => 'Slot hanya acuan; jam pada jadwal tidak diubah otomatis.']);
    }

    public function storeCourse(CourseRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $trashed = Course::onlyTrashed()->where('code', $data['code'])->first();

        if ($trashed !== null) {
            $trashed->restore();
            $trashed->update($data);
            $this->audit->log('course.restored', $trashed, null, $data);

            return to_route('admin.academic.index', ['tab' => 'mata-kuliah'])->with('toast', [
                'type' => 'success',
                'title' => "Mata kuliah {$trashed->name} dipulihkan dan disimpan",
            ]);
        }

        $course = Course::create($data);
        $this->audit->log('course.created', $course, null, $data);

        return to_route('admin.academic.index', ['tab' => 'mata-kuliah'])->with('toast', ['type' => 'success', 'title' => "Mata kuliah {$course->name} disimpan"]);
    }

    public function updateCourse(CourseRequest $request, Course $course): RedirectResponse
    {
        $before = $course->only(['code', 'name', 'sks', 'curriculum']);
        $course->update($request->validated());
        $this->audit->log('course.updated', $course, $before, $request->validated());

        return to_route('admin.academic.index', ['tab' => 'mata-kuliah'])->with('toast', ['type' => 'success', 'title' => "Mata kuliah {$course->name} disimpan"]);
    }

    public function destroyCourse(Course $course): RedirectResponse
    {
        if ($course->offerings()->exists()) {
            return back()->with('error', "{$course->name} masih ditawarkan pada semester. Hapus penawarannya dulu.");
        }

        $this->audit->log('course.deleted', $course, $course->only(['code', 'name', 'sks']));
        $course->delete();

        return back()->with('toast', ['type' => 'success', 'title' => 'Mata kuliah dihapus']);
    }

    public function storeClassGroup(ClassGroupRequest $request): RedirectResponse
    {
        $classGroup = ClassGroup::create($request->validated());
        $this->audit->log('class_group.created', $classGroup, null, $request->validated());

        return to_route('admin.academic.index', ['tab' => 'kelas'])->with('toast', ['type' => 'success', 'title' => "Kelas {$classGroup->name} disimpan"]);
    }

    public function updateClassGroup(ClassGroupRequest $request, ClassGroup $classGroup): RedirectResponse
    {
        $before = $classGroup->only(['name', 'code', 'study_program', 'cohort_year', 'student_count', 'is_active']);
        $classGroup->update($request->validated());
        $this->audit->log('class_group.updated', $classGroup, $before, $request->validated());

        return to_route('admin.academic.index', ['tab' => 'kelas'])->with('toast', ['type' => 'success', 'title' => "Kelas {$classGroup->name} disimpan"]);
    }

    public function destroyClassGroup(ClassGroup $classGroup): RedirectResponse
    {
        if ($classGroup->courseOfferings()->exists() || $classGroup->representatives()->activeOn(now())->exists()) {
            return back()->with('error', "{$classGroup->name} masih punya penawaran kuliah atau Keti aktif. Arsipkan (nonaktifkan) kelas ini sebagai gantinya.");
        }

        $this->audit->log('class_group.deleted', $classGroup, $classGroup->only(['name', 'code']));
        $classGroup->delete();

        return back()->with('toast', ['type' => 'success', 'title' => 'Kelas dihapus']);
    }

    public function batchUpdateClassGroups(Request $request): RedirectResponse
    {
        $action = (string) $request->input('action');

        $rules = [
            'action' => ['required', 'string', 'in:set_student_count,set_cohort_year,set_study_program,activate,archive'],
            'class_ids' => ['required', 'array', 'min:1'],
            'class_ids.*' => ['integer', 'exists:class_groups,id'],
        ];

        if ($action === 'set_student_count') {
            $rules['student_count'] = ['required', 'integer', 'min:1', 'max:500'];
        } elseif ($action === 'set_cohort_year') {
            $rules['cohort_year'] = ['required', 'integer', 'between:2000,2100'];
        } elseif ($action === 'set_study_program') {
            $rules['study_program'] = ['required', 'string', 'max:120'];
        }

        $validated = $request->validate($rules);

        $ids = $validated['class_ids'];
        $count = count($ids);

        DB::transaction(function () use ($action, $ids, $validated): void {
            match ($action) {
                'set_student_count' => ClassGroup::query()->whereIn('id', $ids)->update(['student_count' => (int) $validated['student_count']]),
                'set_cohort_year' => (function () use ($ids, $validated): void {
                    $newYear = (int) $validated['cohort_year'];
                    foreach (ClassGroup::query()->whereIn('id', $ids)->get() as $class) {
                        $name = trim($class->name);
                        if ($class->cohort_year !== null && preg_match('/\b'.preg_quote((string) $class->cohort_year, '/').'$/', $name)) {
                            $name = preg_replace('/\b'.preg_quote((string) $class->cohort_year, '/').'$/', (string) $newYear, $name) ?? $name;
                        }
                        $code = ClassGroup::formatCode($name, $newYear, $class->id);
                        $class->update([
                            'name' => $name,
                            'cohort_year' => $newYear,
                            'code' => $code,
                        ]);
                    }
                })(),
                'set_study_program' => (function () use ($ids, $validated): void {
                    $prodi = ClassGroup::normalizedProgram((string) $validated['study_program']) ?? trim((string) $validated['study_program']);
                    if ($prodi !== '') {
                        ClassGroup::query()->whereIn('id', $ids)->update(['study_program' => $prodi]);
                    }
                })(),
                'activate' => ClassGroup::query()->whereIn('id', $ids)->update(['is_active' => true]),
                'archive' => ClassGroup::query()->whereIn('id', $ids)->update(['is_active' => false]),
            };
        });

        if ($count > 0 && ($firstClass = ClassGroup::find($ids[0]))) {
            $this->audit->log('class_group.batch_updated', $firstClass, null, $validated);
        }

        return to_route('admin.academic.index', ['tab' => 'kelas'])->with('toast', [
            'type' => 'success',
            'title' => "Berhasil memperbarui {$count} kelas",
        ]);
    }

    public function bulkUpdateClasses(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'classes' => ['required', 'array', 'min:1'],
            'classes.*.id' => ['required', 'integer', 'exists:class_groups,id'],
            'classes.*.name' => ['required', 'string', 'max:60'],
            'classes.*.study_program' => ['required', 'string', 'max:120'],
            'classes.*.cohort_year' => ['required', 'integer', 'between:2000,2100'],
            'classes.*.student_count' => ['nullable', 'integer', 'min:1', 'max:500'],
            'classes.*.is_active' => ['nullable'],
        ]);

        $updatedCount = 0;
        $firstUpdatedClass = null;

        DB::transaction(function () use ($validated, &$updatedCount, &$firstUpdatedClass): void {
            foreach ($validated['classes'] as $item) {
                $classGroup = ClassGroup::find($item['id']);
                if (! $classGroup) {
                    continue;
                }

                $isActive = ! empty($item['is_active']);
                $cohortYear = (int) $item['cohort_year'];
                $name = trim($item['name']);
                $studentCount = is_numeric($item['student_count'] ?? null) && (int) $item['student_count'] > 0
                    ? (int) $item['student_count']
                    : null;
                $studyProgram = ClassGroup::normalizedProgram($item['study_program']) ?? trim($item['study_program']);

                if ($classGroup->cohort_year !== null
                    && $classGroup->cohort_year !== $cohortYear
                    && $name === $classGroup->name
                    && preg_match('/\b'.preg_quote((string) $classGroup->cohort_year, '/').'$/', $name)) {
                    $name = preg_replace('/\b'.preg_quote((string) $classGroup->cohort_year, '/').'$/', (string) $cohortYear, $name) ?? $name;
                }

                $code = ClassGroup::formatCode($name, $cohortYear, $classGroup->id);

                $classGroup->update([
                    'name' => $name,
                    'code' => $code,
                    'study_program' => $studyProgram,
                    'cohort_year' => $cohortYear,
                    'student_count' => $studentCount,
                    'is_active' => $isActive,
                ]);

                $firstUpdatedClass ??= $classGroup;
                $updatedCount++;
            }
        });

        if ($firstUpdatedClass !== null) {
            $this->audit->log('class_group.bulk_updated', $firstUpdatedClass, null, ['count' => $updatedCount]);
        }

        return to_route('admin.academic.index', ['tab' => 'kelas'])->with('toast', [
            'type' => 'success',
            'title' => "Berhasil menyimpan {$updatedCount} kelas",
        ]);
    }

    public function storeOffering(OfferingRequest $request, OfferingGeneratorService $offeringGenerator): RedirectResponse
    {
        if ($request->isBulk()) {
            $period = Period::query()->findOrFail((int) $request->validated('period_id'));
            $result = $offeringGenerator->bulkCreate(
                $period,
                array_map('intval', $request->validated('course_ids')),
                array_map('intval', $request->validated('class_group_ids')),
            );

            $skippedNote = $result['skipped'] > 0 ? " ({$result['skipped']} sudah ada sebelumnya)" : '';

            return to_route('admin.academic.index', ['tab' => 'penawaran'])->with('toast', [
                'type' => $result['created'] > 0 ? 'success' : 'info',
                'title' => $result['created'] > 0
                    ? "{$result['created']} penawaran kuliah ditambahkan"
                    : 'Semua penawaran yang dipilih sudah terdaftar',
                'message' => "Atur tim pengajar di Pembagian SKS{$skippedNote}.",
            ]);
        }

        $offering = CourseOffering::create($request->validated());
        $this->audit->log('course_offering.created', $offering, null, $request->validated());

        return to_route('admin.academic.index', ['tab' => 'penawaran'])->with('toast', ['type' => 'success', 'title' => 'Penawaran kuliah ditambahkan', 'message' => 'Atur tim pengajar di Pembagian SKS.']);
    }

    public function generateOfferings(Request $request, OfferingGeneratorService $offeringGenerator): RedirectResponse
    {
        $period = Period::query()->active()->firstOrFail();
        $result = $offeringGenerator->generateFromCurriculum(
            $period,
            $request->boolean('include_electives', true),
            min(8, max(1, $request->integer('max_semester', 6))),
        );

        if ($result['created'] === 0) {
            return to_route('admin.academic.index', ['tab' => 'penawaran'])->with('toast', [
                'type' => 'info',
                'title' => 'Tidak ada penawaran baru untuk dibuat',
                'message' => $result['skipped'] > 0
                    ? "Seluruh {$result['skipped']} penawaran paket semester {$period->name} sudah tersedia."
                    : 'Pastikan data kelas aktif serta kolom prodi dan semester pada master Mata Kuliah sudah terisi.',
            ]);
        }

        $skippedNote = $result['skipped'] > 0 ? " ({$result['skipped']} yang sudah ada dilewati)" : '';

        return to_route('admin.academic.index', ['tab' => 'penawaran'])->with('toast', [
            'type' => 'success',
            'title' => "{$result['created']} penawaran otomatis dibuat",
            'message' => "Mencakup {$result['classes_covered']} kelas pada {$period->name}{$skippedNote}.",
        ]);
    }

    public function copyOfferings(Request $request, OfferingGeneratorService $offeringGenerator): RedirectResponse
    {
        $target = Period::query()->active()->firstOrFail();

        $validated = $request->validate([
            'source_period_id' => ['required', 'integer', Rule::exists('periods', 'id'), Rule::notIn([$target->id])],
            'shift_cohort' => ['sometimes', 'boolean'],
            'copy_lecturers' => ['sometimes', 'boolean'],
        ]);

        $source = Period::query()->findOrFail((int) $validated['source_period_id']);
        $result = $offeringGenerator->copyFromPeriod(
            $source,
            $target,
            $request->boolean('shift_cohort', true),
            $request->boolean('copy_lecturers', false),
        );

        $notes = [];
        if ($result['lecturers_copied'] > 0) {
            $notes[] = "{$result['lecturers_copied']} tim dosen ikut disalin";
        }
        if ($result['skipped'] > 0) {
            $notes[] = "{$result['skipped']} sudah ada";
        }
        if ($result['unmatched_classes'] !== []) {
            $notes[] = count($result['unmatched_classes']).' kelas sumber belum punya pasangan aktif';
        }

        return to_route('admin.academic.index', ['tab' => 'penawaran'])->with('toast', [
            'type' => $result['created'] > 0 ? 'success' : 'info',
            'title' => $result['created'] > 0
                ? "{$result['created']} penawaran disalin dari {$source->name}"
                : "Tidak ada penawaran baru disalin dari {$source->name}",
            'message' => $notes !== [] ? implode(' • ', $notes).'.' : null,
        ]);
    }

    public function destroyOffering(CourseOffering $offering): RedirectResponse
    {
        if ($offering->scheduleSessions()->exists()) {
            return back()->with('error', 'Penawaran ini sudah punya sesi jadwal. Hapus sesinya lewat draf jadwal dulu.');
        }

        $this->audit->log('course_offering.deleted', $offering, $offering->only(['period_id', 'course_id', 'class_group_id']));
        $offering->teachingAssignments()->delete();
        $offering->delete();

        return back()->with('toast', ['type' => 'success', 'title' => 'Penawaran kuliah dihapus']);
    }

    public function batchDeleteOfferings(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'offering_ids' => ['required', 'array', 'min:1'],
            'offering_ids.*' => ['integer', 'exists:course_offerings,id'],
        ]);

        $ids = array_values(array_unique(array_map('intval', $validated['offering_ids'])));
        $protectedCount = CourseOffering::query()->whereIn('id', $ids)->whereHas('scheduleSessions')->count();
        $offerings = CourseOffering::query()->whereIn('id', $ids)->whereDoesntHave('scheduleSessions')->get();

        if ($offerings->isEmpty()) {
            return back()->with('error', "{$protectedCount} penawaran tidak dapat dihapus karena sudah memiliki sesi jadwal di draf.");
        }

        $count = $offerings->count();

        DB::transaction(function () use ($offerings): void {
            foreach ($offerings as $offering) {
                $this->audit->log('course_offering.deleted', $offering, $offering->only(['period_id', 'course_id', 'class_group_id']));
                $offering->teachingAssignments()->delete();
                $offering->delete();
            }
        });

        $toast = [
            'type' => 'success',
            'title' => "Berhasil menghapus {$count} penawaran kuliah",
        ];
        if ($protectedCount > 0) {
            $toast['message'] = "{$protectedCount} penawaran yang sudah memiliki sesi jadwal otomatis dilindungi dan tidak dihapus.";
        }

        return to_route('admin.academic.index', ['tab' => 'penawaran'])->with('toast', $toast);
    }
}
