<?php

namespace App\Http\Controllers\Admin;

use App\Enums\LecturerProfileStatus;
use App\Enums\SessionPhase;
use App\Enums\TeachingRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\TeachingAssignmentRequest;
use App\Models\Academic\ClassGroup;
use App\Models\Academic\CourseOffering;
use App\Models\Academic\Period;
use App\Models\Lecturer\Lecturer;
use App\Models\Lecturer\TeachingAssignment;
use App\Services\Academic\LecturerService;
use App\Services\Academic\TeachingAllocationService;
use App\Services\Academic\TeachingLoadService;
use App\Services\Academic\TeachingPhasePlanner;
use App\Services\Account\AuditLogger;
use App\Services\Scheduling\ScheduleDraftService;
use App\Support\CsvStream;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Pembagian SKS: tim pengajar (pengampu + mitra) per penawaran dan rekap beban vs target dosen.
 */
class TeachingAssignmentController extends Controller
{
    /**
     * @var list<string>
     */
    private const SORTS = ['class', 'course', 'sks'];

    public function __construct(private AuditLogger $audit, private ScheduleDraftService $drafts) {}

    public function index(Request $request, TeachingLoadService $loads, LecturerService $lecturerService): View
    {
        $period = Period::query()->active()->first();
        $keyword = trim((string) $request->query('q'));
        $filter = (string) $request->query('filter', 'semua');
        $rawProdi = trim((string) $request->query('prodi'));
        $prodi = $rawProdi !== '' ? (ClassGroup::normalizedProgram($rawProdi) ?? $rawProdi) : '';
        $semester = trim((string) $request->query('semester'));
        $sort = in_array((string) $request->query('sort'), self::SORTS, true) ? (string) $request->query('sort') : 'class';
        $dir = $request->query('dir') === 'desc' ? 'desc' : 'asc';
        $perPage = $request->integer('per_page', 25);
        if (! in_array($perPage, [15, 25, 50, 100], true)) {
            $perPage = 25;
        }

        ['year' => $periodYear, 'is_ganjil' => $isGanjil] = $this->resolvePeriodTerm($period);

        $semesterOptions = $this->semesterOptions($period, $periodYear, $isGanjil);

        $selectedId = $request->integer('penawaran');

        $offerings = $this->applyOfferingSort(
            $this->filteredOfferingsQuery($period, $keyword, $prodi, $semester, $semesterOptions, $filter, $periodYear, $isGanjil)
                ->join('class_groups', 'course_offerings.class_group_id', '=', 'class_groups.id')
                ->join('courses', 'course_offerings.course_id', '=', 'courses.id')
                ->select('course_offerings.*')
                ->when($selectedId > 0, fn ($q) => $q->orderByRaw('CASE WHEN course_offerings.id = ? THEN 0 ELSE 1 END', [$selectedId])),
            $sort,
            $dir,
        )
            ->paginate($perPage)
            ->withQueryString();

        $classBlockAlternate = $this->classBlockAlternateMap($offerings->getCollection(), $sort);

        $allLoads = $period ? $loads->summary($period) : collect();
        $rekapLoads = $period ? $loads->summary($period, includeZeroLoad: true) : collect();

        $lecturers = Lecturer::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        $loadsByLecturerId = $rekapLoads->keyBy(fn (array $item): int => $item['lecturer']->id);

        $lecturerOptionsById = $lecturers->mapWithKeys(function (Lecturer $lecturer) use ($loadsByLecturerId): array {
            $load = $loadsByLecturerId->get($lecturer->id);
            $assigned = (float) ($load['assigned'] ?? 0.0);
            $max = $load['max'] ?? null;
            $target = $load['target'] ?? null;
            $status = $load['status'] ?? 'Belum ada beban';
            $tone = $load['tone'] ?? 'neutral';
            $meetingSks = (int) ($load['meeting_sks'] ?? 0);

            $sksInfo = $this->formatLecturerSksInfo($assigned, $target, $max, $meetingSks);

            return [$lecturer->id => [
                'id' => $lecturer->id,
                'name' => $lecturer->name,
                'sks_info' => $sksInfo,
                'assigned' => $assigned,
                'target' => $target,
                'max' => $max,
                'status' => $status,
                'tone' => $tone,
                'verified' => $lecturer->profile_status === LecturerProfileStatus::Verified,
            ]];
        });
        $lecturerOptionsEnriched = $lecturerOptionsById->where('verified', true)->values();

        $instructorIdsByOffering = $lecturerService->instructorIdsByOffering($offerings->getCollection(), $lecturers);
        $lecturerOptionsByOffering = collect($instructorIdsByOffering)
            ->map(fn (array $ids): array => $lecturerOptionsById->only($ids)->values()->all());

        $studyPrograms = ClassGroup::query()
            ->whereNotNull('study_program')
            ->when($period !== null, fn (Builder $query) => $query->whereHas('courseOfferings', fn (Builder $oq) => $oq->whereBelongsTo($period)))
            ->distinct()
            ->pluck('study_program')
            ->map(fn (string $name): ?string => ClassGroup::normalizedProgram($name))
            ->filter()
            ->unique()
            ->sort()
            ->mapWithKeys(fn (string $name): array => [
                $name => ClassGroup::studyProgramLabel($name),
            ]);

        $baseCountQuery = $this->filteredOfferingsQuery($period, $keyword, $prodi, $semester, $semesterOptions, 'semua', $periodYear, $isGanjil);
        $totalCount = (clone $baseCountQuery)->count();
        $withoutLeadCount = (clone $baseCountQuery)->whereDoesntHave('teachingAssignments', fn ($aq) => $aq->where('role', TeachingRole::Lead))->count();
        $withLeadCount = $totalCount - $withoutLeadCount;
        $singleTeacherCount = (clone $baseCountQuery)
            ->whereHas('teachingAssignments', fn ($aq) => $aq->where('role', TeachingRole::Lead))
            ->whereDoesntHave('teachingAssignments', fn ($aq) => $aq->where('role', TeachingRole::Partner))
            ->count();
        $teamTeacherCount = (clone $baseCountQuery)
            ->whereHas('teachingAssignments', fn ($aq) => $aq->where('role', TeachingRole::Lead))
            ->whereHas('teachingAssignments', fn ($aq) => $aq->where('role', TeachingRole::Partner))
            ->count();

        $failedFormState = $this->buildFailedFormState($request, $offerings->getCollection());

        return view('admin.teaching.index', [
            'period' => $period,
            'offerings' => $offerings,
            'classBlockAlternate' => $classBlockAlternate,
            'loads' => $allLoads,
            'rekapLoads' => $rekapLoads,
            'withoutLead' => $withoutLeadCount,
            'withLead' => $withLeadCount,
            'singleTeacherCount' => $singleTeacherCount,
            'teamTeacherCount' => $teamTeacherCount,
            'totalCount' => $totalCount,
            'keyword' => $keyword,
            'filter' => $filter,
            'prodi' => $prodi,
            'semester' => $semester,
            'semesterOptions' => $semesterOptions,
            'perPage' => $perPage,
            'sort' => $sort,
            'dir' => $dir,
            'studyPrograms' => $studyPrograms,
            'lecturerOptionsEnriched' => $lecturerOptionsEnriched,
            'allLecturerOptions' => $lecturerOptionsById->values(),
            'lecturerOptionsByOffering' => $lecturerOptionsByOffering,
            'failedFormState' => $failedFormState,
        ]);
    }

    public function export(Request $request): StreamedResponse|RedirectResponse
    {
        $period = Period::query()->active()->first();
        if ($period === null) {
            return to_route('admin.teaching.index')->with('error', 'Belum ada semester aktif.');
        }

        $keyword = trim((string) $request->query('q'));
        $filter = (string) $request->query('filter', 'semua');
        $rawProdi = trim((string) $request->query('prodi'));
        $prodi = $rawProdi !== '' ? (ClassGroup::normalizedProgram($rawProdi) ?? $rawProdi) : '';
        $semester = trim((string) $request->query('semester'));
        $sort = in_array((string) $request->query('sort'), self::SORTS, true) ? (string) $request->query('sort') : 'class';
        $dir = $request->query('dir') === 'desc' ? 'desc' : 'asc';

        ['year' => $periodYear, 'is_ganjil' => $isGanjil] = $this->resolvePeriodTerm($period);
        $semesterOptions = $this->semesterOptions($period, $periodYear, $isGanjil);

        $offerings = $this->applyOfferingSort(
            $this->filteredOfferingsQuery($period, $keyword, $prodi, $semester, $semesterOptions, $filter, $periodYear, $isGanjil)
                ->join('class_groups', 'course_offerings.class_group_id', '=', 'class_groups.id')
                ->join('courses', 'course_offerings.course_id', '=', 'courses.id')
                ->select('course_offerings.*'),
            $sort,
            $dir,
        )->get();

        $rows = $offerings->map(function (CourseOffering $offering): array {
            $leads = $offering->teachingAssignments->where('role', TeachingRole::Lead)->values();
            $partners = $offering->teachingAssignments->where('role', TeachingRole::Partner)->values();
            $distinctCount = $offering->teachingAssignments->pluck('lecturer_id')->unique()->count();
            $schema = match (true) {
                $distinctCount === 0 => 'Kosong',
                $leads->isEmpty() => "Tanpa Pengampu ({$distinctCount})",
                $distinctCount >= 2 => "Team ({$distinctCount})",
                default => 'Tunggal',
            };

            return [
                $offering->classGroup->name,
                $offering->classGroup->study_program ?? '',
                $offering->classGroup->cohort_year ?? '',
                $offering->course->code ?? '',
                $offering->course->name,
                $offering->course->sks,
                $leads->map(fn (TeachingAssignment $l): string => $l->lecturer?->name ?? 'Dosen dihapus')->implode('; '),
                $partners->map(fn (TeachingAssignment $p): string => $p->lecturer?->name ?? 'Dosen dihapus')->implode('; '),
                $schema,
            ];
        });

        return CsvStream::download(
            'pembagian-mengajar-'.now()->toDateString().'.csv',
            [
                'Kelas',
                'Program Studi',
                'Angkatan',
                'Kode MK',
                'Mata Kuliah',
                'SKS',
                'Dosen Pengampu',
                'Dosen Mitra',
                'Skema',
            ],
            $rows,
        );
    }

    public function previewAllocation(Request $request, TeachingAllocationService $allocator): View|RedirectResponse
    {
        $period = Period::query()->active()->first();
        if ($period === null) {
            return to_route('admin.teaching.index')->with('error', 'Belum ada semester aktif.');
        }

        $mode = $request->query('mode') === TeachingAllocationService::MODE_REBUILD
            ? TeachingAllocationService::MODE_REBUILD
            : TeachingAllocationService::MODE_REBALANCE;

        $fillPartners = $request->has('fill_partners')
            ? $request->boolean('fill_partners')
            : $mode === TeachingAllocationService::MODE_REBUILD;

        $plan = $allocator->preview($period, mode: $mode, fillPartners: $fillPartners);

        return view('admin.teaching.allocation-preview', [
            'period' => $period,
            'plan' => $plan,
            'mode' => $mode,
            'fillPartners' => $fillPartners,
        ]);
    }

    public function applyAllocation(Request $request, TeachingAllocationService $allocator): RedirectResponse
    {
        if (Period::query()->active()->doesntExist()) {
            return to_route('admin.teaching.index')->with('error', 'Belum ada semester aktif.');
        }

        $validated = $request->validate([
            'fingerprint' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'mode' => ['nullable', 'string', Rule::in([TeachingAllocationService::MODE_REBALANCE, TeachingAllocationService::MODE_REBUILD])],
            'fill_partners' => ['nullable', 'boolean'],
        ]);

        $mode = $validated['mode'] ?? TeachingAllocationService::MODE_REBALANCE;
        $fillPartners = array_key_exists('fill_partners', $validated)
            ? (bool) $validated['fill_partners']
            : $mode === TeachingAllocationService::MODE_REBUILD;

        $result = $allocator->apply($validated['fingerprint'], mode: $mode, fillPartners: $fillPartners);
        $assigned = $result['assigned'] ?? 0;
        $trimmed = $result['trimmed'] ?? 0;
        $moved = $result['count'];
        $replaced = $result['replaced'] ?? 0;

        if ($mode === TeachingAllocationService::MODE_REBUILD) {
            $title = $replaced > 0
                ? "Susunan baru diterapkan: {$replaced} penugasan tak terkunci diganti dengan {$assigned} penugasan merata."
                : "Susunan baru diterapkan: {$assigned} penugasan diisi secara merata.";
        } else {
            $parts = [];
            if ($assigned > 0) {
                $parts[] = "{$assigned} penugasan diisi";
            }
            if ($trimmed > 0) {
                $parts[] = "{$trimmed} anggota tim berlebih dirampingkan";
            }
            if ($moved > 0) {
                $parts[] = "{$moved} penugasan dipindah";
            }

            $title = $parts !== []
                ? implode(', ', $parts).'.'
                : 'Pembagian beban berhasil diterapkan.';
        }

        return to_route('admin.teaching.index')
            ->with('allocation_draft', $result['draft_id'])
            ->with('toast', ['type' => 'success', 'title' => $title]);
    }

    public function previewPhases(TeachingPhasePlanner $planner): View|RedirectResponse
    {
        $period = Period::query()->active()->first();
        if ($period === null) {
            return to_route('admin.teaching.index')->with('error', 'Belum ada semester aktif.');
        }

        return view('admin.teaching.phase-preview', ['period' => $period, 'plan' => $planner->preview($period)]);
    }

    public function applyPhases(Request $request, TeachingPhasePlanner $planner): RedirectResponse
    {
        if (Period::query()->active()->doesntExist()) {
            return to_route('admin.teaching.index')->with('error', 'Belum ada semester aktif.');
        }

        $validated = $request->validate(['fingerprint' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/']]);
        $count = $planner->apply($validated['fingerprint']);

        return to_route('admin.teaching.index')->with('toast', [
            'type' => 'success',
            'title' => "Fase mengajar untuk {$count} penawaran telah disimpan.",
        ]);
    }

    public function store(TeachingAssignmentRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        $outcome = DB::transaction(function () use ($validated): array {
            if ($validated['role'] === TeachingRole::Lead->value) {
                $existingLead = TeachingAssignment::query()
                    ->where('course_offering_id', $validated['course_offering_id'])
                    ->where('role', TeachingRole::Lead)
                    ->first();

                if ($existingLead) {
                    if ($existingLead->is_locked) {
                        return ['error' => 'Pengampu utama terkunci. Buka kunci dulu sebelum mengganti pengampu.'];
                    }

                    $before = $existingLead->only(['lecturer_id', 'role', 'phase']);
                    $existingLead->update([
                        'lecturer_id' => $validated['lecturer_id'],
                        'phase' => $validated['phase'],
                    ]);
                    $this->audit->log('teaching_assignment.updated', $existingLead, $before, $validated);

                    return ['title' => 'Dosen pengampu utama berhasil diperbarui'];
                }
            }

            if ($validated['role'] === TeachingRole::Partner->value) {
                $hasOtherPartner = TeachingAssignment::query()
                    ->where('course_offering_id', $validated['course_offering_id'])
                    ->where('role', TeachingRole::Partner)
                    ->exists();

                if ($hasOtherPartner) {
                    return ['error' => 'Satu kelas maksimal memiliki 1 dosen pengampu dan 1 dosen mitra. Edit atau hapus mitra yang ada terlebih dahulu.'];
                }
            }

            $assignment = TeachingAssignment::create($validated);
            $this->audit->log('teaching_assignment.created', $assignment, null, $validated);

            return ['title' => 'Pengajar ditambahkan ke tim'];
        });

        if (isset($outcome['error'])) {
            return back()->with('error', $outcome['error']);
        }

        $period = Period::query()->active()->first();
        if ($period) {
            $this->drafts->syncOfferings($period, [$validated['course_offering_id']]);
        }

        return back()->with('toast', ['type' => 'success', 'title' => $outcome['title']]);
    }

    public function update(Request $request, TeachingAssignment $assignment): RedirectResponse
    {
        if ($assignment->is_locked) {
            return back()->with('error', 'Penugasan terkunci. Buka kunci dulu sebelum mengubah data.');
        }

        $validated = $request->validate([
            'lecturer_id' => [
                'required',
                Rule::exists('lecturers', 'id')->whereNull('deleted_at'),
                Rule::unique('teaching_assignments')
                    ->ignore($assignment->id)
                    ->where(fn ($query) => $query->where('course_offering_id', $assignment->course_offering_id)),
            ],
            'role' => ['required', Rule::enum(TeachingRole::class)],
            'phase' => ['required', Rule::enum(SessionPhase::class)],
        ], [
            'lecturer_id.unique' => 'Dosen ini sudah terdaftar dalam tim pengajar pada kelas ini.',
        ]);

        $error = DB::transaction(function () use ($assignment, $validated): ?string {
            if ($validated['role'] === TeachingRole::Partner->value) {
                $hasOtherPartner = TeachingAssignment::query()
                    ->where('course_offering_id', $assignment->course_offering_id)
                    ->where('role', TeachingRole::Partner)
                    ->where('id', '!=', $assignment->id)
                    ->exists();

                if ($hasOtherPartner) {
                    return 'Satu kelas maksimal memiliki 1 dosen mitra. Edit atau hapus mitra yang ada terlebih dahulu.';
                }
            }

            if ($validated['role'] === TeachingRole::Lead->value) {
                $otherLead = TeachingAssignment::query()
                    ->where('course_offering_id', $assignment->course_offering_id)
                    ->where('id', '!=', $assignment->id)
                    ->where('role', TeachingRole::Lead)
                    ->first();

                if ($otherLead) {
                    if ($otherLead->is_locked) {
                        return 'Pengampu utama saat ini sedang terkunci.';
                    }

                    $hasExistingPartner = TeachingAssignment::query()
                        ->where('course_offering_id', $assignment->course_offering_id)
                        ->where('role', TeachingRole::Partner)
                        ->where('id', '!=', $assignment->id)
                        ->exists();

                    if ($hasExistingPartner) {
                        return 'Kelas ini sudah memiliki dosen mitra lain. Hapus atau ganti mitra tersebut sebelum menukar peran pengampu.';
                    }

                    $otherLead->update(['role' => TeachingRole::Partner]);
                }
            }

            $before = $assignment->only(['lecturer_id', 'role', 'phase']);
            $assignment->update($validated);

            $this->audit->log('teaching_assignment.updated', $assignment, $before, $validated);

            return null;
        });

        if ($error !== null) {
            return back()->with('error', $error);
        }

        $period = Period::query()->active()->first();
        if ($period) {
            $this->drafts->syncOfferings($period, [$assignment->course_offering_id]);
        }

        return back()->with('toast', ['type' => 'success', 'title' => 'Penugasan mengajar berhasil diperbarui']);
    }

    public function batchStore(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'offering_ids' => ['required', 'array', 'min:1'],
            'offering_ids.*' => ['required', 'exists:course_offerings,id'],
            'lecturer_id' => ['required', Rule::exists('lecturers', 'id')->whereNull('deleted_at')],
            'role' => ['required', Rule::enum(TeachingRole::class)],
            'phase' => ['required', Rule::enum(SessionPhase::class)],
        ]);

        $lecturer = Lecturer::findOrFail($validated['lecturer_id']);
        $offeringIds = array_values(array_unique(array_map('intval', $validated['offering_ids'])));
        $targetLecturerId = (int) $validated['lecturer_id'];

        $result = DB::transaction(function () use ($offeringIds, $targetLecturerId, $validated): array {
            $assignedCount = 0;
            $skippedLockedCount = 0;
            $skippedPartnerCount = 0;
            $skippedConflictCount = 0;
            $skippedUnchangedCount = 0;
            $updatedOfferingIds = [];

            foreach ($offeringIds as $offeringId) {
                if ($validated['role'] === TeachingRole::Lead->value) {
                    $existingLead = TeachingAssignment::query()
                        ->where('course_offering_id', $offeringId)
                        ->where('role', TeachingRole::Lead)
                        ->first();

                    if ($existingLead) {
                        if ($existingLead->is_locked) {
                            $skippedLockedCount++;

                            continue;
                        }

                        $conflict = TeachingAssignment::query()
                            ->where('course_offering_id', $offeringId)
                            ->where('id', '!=', $existingLead->id)
                            ->where('lecturer_id', $targetLecturerId)
                            ->exists();

                        if ($conflict) {
                            $skippedConflictCount++;

                            continue;
                        }

                        if ((int) $existingLead->lecturer_id === $targetLecturerId && $existingLead->phase->value === $validated['phase']) {
                            $skippedUnchangedCount++;

                            continue;
                        }

                        $before = $existingLead->only(['lecturer_id', 'role', 'phase']);
                        $existingLead->update([
                            'lecturer_id' => $targetLecturerId,
                            'phase' => $validated['phase'],
                        ]);
                        $this->audit->log('teaching_assignment.updated', $existingLead, $before, $existingLead->toArray());
                        $assignedCount++;
                        $updatedOfferingIds[] = $offeringId;

                        continue;
                    }
                }

                $existingForLecturer = TeachingAssignment::query()
                    ->where('course_offering_id', $offeringId)
                    ->where('lecturer_id', $targetLecturerId)
                    ->first();

                if ($existingForLecturer) {
                    if ($existingForLecturer->role->value === $validated['role'] && $existingForLecturer->phase->value === $validated['phase']) {
                        $skippedUnchangedCount++;
                    } else {
                        $skippedConflictCount++;
                    }

                    continue;
                }

                if ($validated['role'] === TeachingRole::Partner->value) {
                    $hasOtherPartner = TeachingAssignment::query()
                        ->where('course_offering_id', $offeringId)
                        ->where('role', TeachingRole::Partner)
                        ->exists();

                    if ($hasOtherPartner) {
                        $skippedPartnerCount++;

                        continue;
                    }
                }

                $assignment = TeachingAssignment::create([
                    'course_offering_id' => $offeringId,
                    'lecturer_id' => $targetLecturerId,
                    'role' => $validated['role'],
                    'phase' => $validated['phase'],
                ]);

                $this->audit->log('teaching_assignment.created', $assignment, null, $assignment->toArray());
                $assignedCount++;
                $updatedOfferingIds[] = $offeringId;
            }

            return [
                'assigned' => $assignedCount,
                'locked' => $skippedLockedCount,
                'partner' => $skippedPartnerCount,
                'conflict' => $skippedConflictCount,
                'unchanged' => $skippedUnchangedCount,
                'updated_offering_ids' => $updatedOfferingIds,
            ];
        });

        $period = Period::query()->active()->first();
        if ($period !== null && $result['updated_offering_ids'] !== []) {
            $this->drafts->syncOfferings($period, $result['updated_offering_ids']);
        }

        $skipParts = [];
        if ($result['locked'] > 0) {
            $skipParts[] = "{$result['locked']} kelas terkunci";
        }
        if ($result['partner'] > 0) {
            $skipParts[] = "{$result['partner']} kelas sudah memiliki 1 dosen mitra";
        }
        if ($result['conflict'] > 0) {
            $skipParts[] = "{$result['conflict']} kelas sudah memuat dosen ini pada peran/fase lain";
        }
        if ($result['unchanged'] > 0) {
            $skipParts[] = "{$result['unchanged']} kelas tidak berubah";
        }

        $skipMessage = $skipParts !== [] ? 'Dilewati: '.implode(', ', $skipParts).'.' : null;

        if ($result['assigned'] === 0) {
            return back()->with('toast', [
                'type' => 'warning',
                'title' => 'Tidak ada kelas yang diperbarui',
                'message' => $skipMessage ?? 'Semua kelas terpilih sudah memiliki penugasan yang sama, bentrok, atau pengampunya terkunci.',
            ]);
        }

        return back()->with('toast', [
            'type' => 'success',
            'title' => "{$result['assigned']} kelas berhasil ditugaskan ke {$lecturer->name}",
            ...($skipMessage !== null ? ['message' => $skipMessage] : []),
        ]);
    }

    public function toggleLock(TeachingAssignment $assignment): RedirectResponse
    {
        $assignment->update(['is_locked' => ! $assignment->is_locked]);
        $this->audit->log('teaching_assignment.lock', $assignment, null, ['is_locked' => $assignment->is_locked]);

        return back()->with('toast', ['type' => 'success', 'title' => $assignment->is_locked ? 'Penugasan dikunci' : 'Kunci penugasan dibuka']);
    }

    public function destroy(TeachingAssignment $assignment): RedirectResponse
    {
        if ($assignment->is_locked) {
            return back()->with('error', 'Penugasan terkunci. Buka kunci dulu sebelum menghapus.');
        }

        $offeringId = $assignment->course_offering_id;
        $this->audit->log('teaching_assignment.deleted', $assignment, $assignment->only(['course_offering_id', 'lecturer_id', 'role', 'phase']));
        $assignment->delete();

        $period = Period::query()->active()->first();
        if ($period) {
            $this->drafts->syncOfferings($period, [$offeringId]);
        }

        return back()->with('toast', ['type' => 'success', 'title' => 'Pengajar dihapus dari tim']);
    }

    /**
     * Urai tahun ajaran awal dan jenis semester (Ganjil/Genap) dari periode aktif.
     *
     * @return array{year: int, is_ganjil: bool}
     */
    private function resolvePeriodTerm(?Period $period): array
    {
        $parsed = $period?->parsedTerm();
        if ($parsed !== null) {
            return [
                'year' => $parsed['year'],
                'is_ganjil' => $parsed['term'] === 'ganjil',
            ];
        }

        return [
            'year' => (int) ($period?->start_date?->format('Y') ?? now()->year),
            'is_ganjil' => $period ? ! str_contains(strtolower($period->name), 'genap') : true,
        ];
    }

    /**
     * Format informasi ringkas beban SKS dosen untuk dropdown pemilihan dosen.
     */
    private function formatLecturerSksInfo(float $assigned, ?float $target, ?float $max, int $meetingSks): string
    {
        $assignedText = $this->formatSksNumber($assigned);
        $base = match (true) {
            $target !== null && $max !== null => "{$assignedText}/{$this->formatSksNumber($target)} SKS • maks {$this->formatSksNumber($max)}",
            $max !== null => "{$assignedText} SKS • maks {$this->formatSksNumber($max)}",
            $target !== null => "{$assignedText}/{$this->formatSksNumber($target)} SKS",
            default => "{$assignedText} SKS",
        };

        if ($meetingSks > 0) {
            return "{$base} • {$meetingSks} SKS×pert.";
        }

        return $base;
    }

    private function formatSksNumber(float $value): string
    {
        $formatted = number_format($value, 2, '.', '');

        return rtrim(rtrim($formatted, '0'), '.');
    }

    /**
     * Pulihkan state modal Quick Assign / Batch Assign saat validasi gagal agar error tampil inline di modal.
     *
     * @param  Collection<int, CourseOffering>  $pageOfferings
     * @return array<string, mixed>|null
     */
    private function buildFailedFormState(Request $request, Collection $pageOfferings): ?array
    {
        $errors = $request->session()->get('errors');
        if (! $errors instanceof ViewErrorBag || ! $errors->any()) {
            return null;
        }

        $oldForm = (string) $request->old('form', '');
        if ($oldForm === 'batch_assign') {
            $selectedIds = array_values(array_unique(array_filter(
                array_map('intval', (array) $request->old('offering_ids', [])),
                static fn (int $id): bool => $id > 0,
            )));

            return [
                'form' => 'batch_assign',
                'selectedIds' => $selectedIds,
                'lecturerId' => (string) $request->old('lecturer_id', ''),
                'role' => (string) $request->old('role', TeachingRole::Lead->value),
                'phase' => (string) $request->old('phase', SessionPhase::Full->value),
            ];
        }

        if ($oldForm === 'quick_assign') {
            $offeringId = (int) $request->old('course_offering_id', 0);
            if ($offeringId <= 0) {
                return null;
            }

            /** @var CourseOffering|null $offering */
            $offering = $pageOfferings->firstWhere('id', $offeringId)
                ?? CourseOffering::with(['course', 'classGroup', 'teachingAssignments.lecturer'])->find($offeringId);

            if ($offering === null) {
                return null;
            }

            $team = $offering->teachingAssignments->map(fn (TeachingAssignment $assignment): array => [
                'id' => $assignment->id,
                'lecturer_id' => $assignment->lecturer_id,
                'lecturer_name' => $assignment->lecturer?->name ?? 'Dosen dihapus',
                'lecturer_is_active' => (bool) ($assignment->lecturer?->is_active ?? false),
                'role' => $assignment->role->value,
                'role_label' => $assignment->role === TeachingRole::Lead ? 'Pengampu' : 'Mitra',
                'phase' => $assignment->phase->value,
                'phase_label' => $assignment->phaseLabel(),
                'is_locked' => (bool) $assignment->is_locked,
            ])->values()->all();

            $editingId = (int) $request->old('editing_assignment_id', 0);

            return [
                'form' => 'quick_assign',
                'editingAssignmentId' => $editingId > 0 ? $editingId : null,
                'lecturerId' => (string) $request->old('lecturer_id', ''),
                'phase' => (string) $request->old('phase', SessionPhase::Full->value),
                'offering' => [
                    'id' => $offering->id,
                    'course' => $offering->course->name,
                    'classGroup' => $offering->classGroup->name,
                    'sks' => $offering->course->sks,
                    'role' => (string) $request->old('role', TeachingRole::Lead->value),
                    'team' => $team,
                ],
            ];
        }

        return null;
    }

    /**
     * @return Collection<int, array{value: string, cohort: int, label: string}>
     */
    private function semesterOptions(?Period $period, int $periodYear, bool $isGanjil): Collection
    {
        $cohorts = ClassGroup::query()
            ->whereNotNull('cohort_year')
            ->when($period !== null, fn (Builder $query) => $query->whereHas('courseOfferings', fn (Builder $oq) => $oq->whereBelongsTo($period)))
            ->distinct()
            ->orderByDesc('cohort_year')
            ->pluck('cohort_year');

        return $cohorts->map(function (int $cohort) use ($periodYear, $isGanjil): array {
            $diff = $periodYear - $cohort;
            $sem = ($diff * 2) + ($isGanjil ? 1 : 2);
            if ($sem < 1) {
                return [
                    'value' => (string) $cohort,
                    'cohort' => $cohort,
                    'label' => "Angkatan {$cohort}",
                ];
            }

            if ($sem <= 8) {
                return [
                    'value' => (string) $sem,
                    'cohort' => $cohort,
                    'label' => "Semester {$sem} ({$cohort})",
                ];
            }

            return [
                'value' => (string) $cohort,
                'cohort' => $cohort,
                'label' => "Mengulang ({$cohort})",
            ];
        })->values();
    }

    /**
     * @param  Collection<int, array{value: string, cohort: int, label: string}>  $semesterOptions
     * @return Builder<CourseOffering>
     */
    private function filteredOfferingsQuery(
        ?Period $period,
        string $keyword,
        string $prodi,
        string $semester,
        Collection $semesterOptions,
        string $filter,
        int $periodYear,
        bool $isGanjil,
    ): Builder {
        $query = CourseOffering::query()
            ->when($period, fn ($q) => $q->whereBelongsTo($period))
            ->with(['course', 'classGroup', 'teachingAssignments.lecturer']);

        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->whereHas('course', function ($cq) use ($keyword) {
                    $cq->where('name', 'like', "%{$keyword}%")
                        ->orWhere('code', 'like', "%{$keyword}%");
                })->orWhereHas('classGroup', function ($gq) use ($keyword) {
                    $gq->where('name', 'like', "%{$keyword}%")
                        ->orWhere('study_program', 'like', "%{$keyword}%");
                })->orWhereHas('teachingAssignments.lecturer', function ($lq) use ($keyword) {
                    $lq->where('name', 'like', "%{$keyword}%");
                });
            });
        }

        if ($prodi !== '') {
            $query->whereHas('classGroup', fn (Builder $gq) => $gq->whereStudyProgramMatches($prodi));
        }

        if ($semester !== '') {
            $matchedOpt = $semesterOptions->firstWhere('value', $semester);
            if ($matchedOpt) {
                $query->whereHas('classGroup', fn ($gq) => $gq->where('cohort_year', $matchedOpt['cohort']));
            } elseif (is_numeric($semester) && (int) $semester >= 2000) {
                $query->whereHas('classGroup', fn ($gq) => $gq->where('cohort_year', (int) $semester));
            } elseif (is_numeric($semester) && (int) $semester >= 1) {
                $offset = (int) $semester - ($isGanjil ? 1 : 2);
                if ($offset < 0 || $offset % 2 !== 0) {
                    $query->whereRaw('1 = 0');
                } else {
                    $cohort = $periodYear - intdiv($offset, 2);
                    $query->whereHas('classGroup', fn ($gq) => $gq->where('cohort_year', $cohort));
                }
            }
        }

        if ($filter === 'tanpa_pengampu') {
            $query->whereDoesntHave('teachingAssignments', fn ($aq) => $aq->where('role', TeachingRole::Lead));
        } elseif ($filter === 'lengkap') {
            $query->whereHas('teachingAssignments', fn ($aq) => $aq->where('role', TeachingRole::Lead));
        } elseif ($filter === 'tunggal') {
            $query->whereHas('teachingAssignments', fn ($aq) => $aq->where('role', TeachingRole::Lead))
                ->whereDoesntHave('teachingAssignments', fn ($aq) => $aq->where('role', TeachingRole::Partner));
        } elseif ($filter === 'tim_mitra') {
            $query->whereHas('teachingAssignments', fn ($aq) => $aq->where('role', TeachingRole::Lead))
                ->whereHas('teachingAssignments', fn ($aq) => $aq->where('role', TeachingRole::Partner));
        }

        return $query;
    }

    /**
     * Terapkan urutan daftar penawaran; default per blok angkatan terbaru lalu abjad kelas.
     *
     * @param  Builder<CourseOffering>  $query
     * @return Builder<CourseOffering>
     */
    private function applyOfferingSort(Builder $query, string $sort, string $dir): Builder
    {
        if ($sort === 'course') {
            return $query->orderBy('courses.name', $dir)->orderBy('class_groups.name');
        }

        if ($sort === 'sks') {
            return $query->orderBy('courses.sks', $dir)->orderBy('class_groups.name')->orderBy('courses.name');
        }

        return $query
            ->orderByRaw('class_groups.cohort_year is null')
            ->orderBy('class_groups.cohort_year', $dir === 'desc' ? 'asc' : 'desc')
            ->orderBy('class_groups.name', $dir)
            ->orderBy('courses.name');
    }

    /**
     * Tandai warna selang-seling per blok kelas pada halaman saat ini.
     *
     * @param  Collection<int, CourseOffering>  $offerings
     * @return array<int, bool>
     */
    private function classBlockAlternateMap(Collection $offerings, string $sort): array
    {
        if ($sort !== 'class' || $offerings->isEmpty()) {
            return [];
        }

        $alternateByOffering = [];
        $blockIndex = -1;
        $previousClassId = null;

        foreach ($offerings as $offering) {
            $classId = $offering->class_group_id;
            if ($classId !== $previousClassId) {
                $blockIndex++;
                $previousClassId = $classId;
            }

            $alternateByOffering[$offering->id] = $blockIndex % 2 === 1;
        }

        return $alternateByOffering;
    }
}
