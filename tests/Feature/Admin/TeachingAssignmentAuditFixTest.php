<?php

namespace Tests\Feature\Admin;

use App\Enums\SessionPhase;
use App\Enums\TeachingRole;
use App\Models\Academic\ClassGroup;
use App\Models\Academic\Course;
use App\Models\Academic\CourseOffering;
use App\Models\Academic\Period;
use App\Models\Lecturer\Lecturer;
use App\Models\Lecturer\LecturerExpertise;
use App\Models\Lecturer\TeachingAssignment;
use App\Models\User\AuditLog;
use App\Models\User\User;
use App\Services\Academic\TeachingLoadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeachingAssignmentAuditFixTest extends TestCase
{
    use RefreshDatabase;

    private Period $period;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 11, 5)->setTime(9, 0));
        $this->period = Period::factory()->create([
            'name' => 'Ganjil 2026/2027',
            'start_date' => '2026-09-01',
            'end_date' => '2027-01-15',
            'is_active' => true,
        ]);
        $this->admin = User::factory()->admin()->create();
    }

    private function lecturerWithTarget(string $name, float $target, float $max): Lecturer
    {
        $lecturer = Lecturer::factory()->create(['name' => $name]);
        $lecturer->loadTargets()->create([
            'period_id' => $this->period->id,
            'target_sks' => $target,
            'max_sks' => $max,
        ]);

        return $lecturer;
    }

    private function allowCourse(Lecturer $lecturer, Course $course): void
    {
        $lecturer->expertises()->create([
            'course_id' => $course->id,
            'field' => LecturerExpertise::ADMIN_TEACHING,
        ]);
    }

    public function test_allocation_apply_handles_chained_moves_on_same_offering_without_unique_constraint_error(): void
    {
        $course1 = Course::factory()->create(['name' => 'Algoritma', 'sks' => 3]);
        $course2 = Course::factory()->create(['name' => 'Basis Data', 'sks' => 3]);
        $course3 = Course::factory()->create(['name' => 'Jaringan', 'sks' => 3]);
        $course4 = Course::factory()->create(['name' => 'Sistem Operasi', 'sks' => 3]);

        $lecturerA = $this->lecturerWithTarget('Dosen A', 3, 6);
        $lecturerB = $this->lecturerWithTarget('Dosen B', 3, 3);
        $lecturerC = $this->lecturerWithTarget('Dosen C', 4, 4);
        $lecturerD = $this->lecturerWithTarget('Dosen D', 3, 3);

        $this->allowCourse($lecturerA, $course1);
        $this->allowCourse($lecturerC, $course1);
        $this->allowCourse($lecturerD, $course2);

        $offering1 = CourseOffering::factory()->for($this->period)->for($course1)->create();
        $offering2 = CourseOffering::factory()->for($this->period)->for($course2)->create();
        $offering3 = CourseOffering::factory()->for($this->period)->for($course3)->create();
        $offering4 = CourseOffering::factory()->for($this->period)->for($course4)->create();

        // Buat B (id lebih kecil) lalu A (id lebih besar) pada penawaran & fase yang sama agar urutan $moves menghasilkan B -> A sebelum A -> C.
        $assignmentB = TeachingAssignment::factory()->for($offering1, 'courseOffering')->for($lecturerB)->create([
            'role' => TeachingRole::Lead,
            'phase' => SessionPhase::Full,
            'is_locked' => false,
        ]);
        $assignmentA = TeachingAssignment::factory()->for($offering1, 'courseOffering')->for($lecturerA)->create([
            'role' => TeachingRole::Partner,
            'phase' => SessionPhase::Full,
            'is_locked' => false,
        ]);
        TeachingAssignment::factory()->for($offering2, 'courseOffering')->for($lecturerA)->create([
            'role' => TeachingRole::Lead,
            'phase' => SessionPhase::Full,
            'is_locked' => false,
        ]);
        TeachingAssignment::factory()->for($offering4, 'courseOffering')->for($lecturerA)->create([
            'role' => TeachingRole::Lead,
            'phase' => SessionPhase::Full,
            'is_locked' => true,
        ]);
        TeachingAssignment::factory()->for($offering3, 'courseOffering')->for($lecturerB)->create([
            'role' => TeachingRole::Lead,
            'phase' => SessionPhase::Full,
            'is_locked' => true,
        ]);

        $plan = $this->actingAs($this->admin)
            ->get(route('admin.teaching.allocation.preview'))
            ->assertOk()
            ->viewData('plan');

        $offering1Moves = array_values(array_filter(
            $plan['moves'],
            static fn (array $move): bool => $move['offering_id'] === $offering1->id,
        ));

        $this->assertCount(2, $offering1Moves);
        $this->assertSame($lecturerB->id, $offering1Moves[0]['from']);
        $this->assertSame($lecturerA->id, $offering1Moves[0]['to']);
        $this->assertSame($lecturerA->id, $offering1Moves[1]['from']);
        $this->assertSame($lecturerC->id, $offering1Moves[1]['to']);

        $this->post(route('admin.teaching.allocation.apply'), ['fingerprint' => $plan['fingerprint']])
            ->assertRedirect(route('admin.teaching.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame($lecturerA->id, $assignmentB->fresh()->lecturer_id);
        $this->assertSame($lecturerC->id, $assignmentA->fresh()->lecturer_id);
    }

    public function test_same_lecturer_cannot_be_assigned_twice_on_same_offering_across_different_phases(): void
    {
        $offering = CourseOffering::factory()->for($this->period)->create();
        $lecturerA = Lecturer::factory()->create(['name' => 'Dosen A']);
        $lecturerB = Lecturer::factory()->create(['name' => 'Dosen B']);

        TeachingAssignment::factory()->for($offering, 'courseOffering')->for($lecturerA)->create([
            'role' => TeachingRole::Lead,
            'phase' => SessionPhase::BeforeUts,
        ]);

        // store(): menolak dosen yang sama ditambahkan lagi sebagai mitra di fase berbeda.
        $this->actingAs($this->admin)
            ->from(route('admin.teaching.index'))
            ->post(route('admin.teaching.store'), [
                'form' => 'quick_assign',
                'course_offering_id' => $offering->id,
                'lecturer_id' => $lecturerA->id,
                'role' => TeachingRole::Partner->value,
                'phase' => SessionPhase::AfterUts->value,
            ])
            ->assertRedirect(route('admin.teaching.index'))
            ->assertSessionHasErrors('lecturer_id');

        $this->assertSame(1, $offering->teachingAssignments()->count());

        // update(): menolak mengganti mitra menjadi dosen yang sudah menjadi pengampu pada fase berbeda.
        $partnerAssignment = TeachingAssignment::factory()->for($offering, 'courseOffering')->for($lecturerB)->create([
            'role' => TeachingRole::Partner,
            'phase' => SessionPhase::AfterUts,
        ]);

        $this->from(route('admin.teaching.index'))
            ->put(route('admin.teaching.update', $partnerAssignment), [
                'form' => 'quick_assign',
                'course_offering_id' => $offering->id,
                'editing_assignment_id' => $partnerAssignment->id,
                'lecturer_id' => $lecturerA->id,
                'role' => TeachingRole::Partner->value,
                'phase' => SessionPhase::AfterUts->value,
            ])
            ->assertRedirect(route('admin.teaching.index'))
            ->assertSessionHasErrors('lecturer_id');

        $this->assertSame($lecturerB->id, $partnerAssignment->fresh()->lecturer_id);

        // batchStore(): melewati kelas saat dosen sudah terdaftar pada peran/fase lain di penawaran sama.
        $offeringSolo = CourseOffering::factory()->for($this->period)->create();
        TeachingAssignment::factory()->for($offeringSolo, 'courseOffering')->for($lecturerA)->create([
            'role' => TeachingRole::Lead,
            'phase' => SessionPhase::BeforeUts,
        ]);

        $this->from(route('admin.teaching.index'))
            ->post(route('admin.teaching.batch'), [
                'form' => 'batch_assign',
                'offering_ids' => [$offeringSolo->id],
                'lecturer_id' => $lecturerA->id,
                'role' => TeachingRole::Partner->value,
                'phase' => SessionPhase::AfterUts->value,
            ])
            ->assertRedirect(route('admin.teaching.index'))
            ->assertSessionHas('toast.type', 'warning');

        $this->assertSame(1, $offeringSolo->teachingAssignments()->count());
    }

    public function test_failed_modal_validation_populates_recovery_state_for_quick_and_batch_modals(): void
    {
        $offering = CourseOffering::factory()->for($this->period)->create();
        $lecturer = Lecturer::factory()->create();
        TeachingAssignment::factory()->for($offering, 'courseOffering')->for($lecturer)->create([
            'role' => TeachingRole::Lead,
            'phase' => SessionPhase::BeforeUts,
        ]);

        $quickResponse = $this->actingAs($this->admin)
            ->followingRedirects()
            ->from(route('admin.teaching.index'))
            ->post(route('admin.teaching.store'), [
                'form' => 'quick_assign',
                'course_offering_id' => $offering->id,
                'lecturer_id' => $lecturer->id,
                'role' => TeachingRole::Partner->value,
                'phase' => SessionPhase::AfterUts->value,
            ])
            ->assertOk();

        $quickState = $quickResponse->viewData('failedFormState');
        $this->assertSame('quick_assign', $quickState['form']);
        $this->assertSame($offering->id, $quickState['offering']['id']);
        $this->assertSame((string) $lecturer->id, $quickState['lecturerId']);
        $quickResponse
            ->assertSee('data-validation-errors="true"', false)
            ->assertSee('Penugasan belum dapat disimpan');

        $deletedLecturer = Lecturer::factory()->create();
        $deletedLecturer->delete();

        $batchResponse = $this->followingRedirects()
            ->from(route('admin.teaching.index'))
            ->post(route('admin.teaching.batch'), [
                'form' => 'batch_assign',
                'offering_ids' => [$offering->id],
                'lecturer_id' => $deletedLecturer->id,
                'role' => TeachingRole::Lead->value,
                'phase' => SessionPhase::Full->value,
            ])
            ->assertOk();

        $batchState = $batchResponse->viewData('failedFormState');
        $this->assertSame('batch_assign', $batchState['form']);
        $this->assertSame([$offering->id], $batchState['selectedIds']);
        $batchResponse
            ->assertSee('data-validation-errors="true"', false)
            ->assertSee('Penugasan massal belum dapat disimpan');
    }

    public function test_semester_filter_and_options_are_accurate_in_even_semester_and_handle_future_cohort(): void
    {
        $this->period->update([
            'name' => 'Genap 2025/2026',
            'start_date' => '2026-02-02',
            'end_date' => '2026-06-20',
        ]);

        $class2026 = ClassGroup::factory()->create(['name' => 'PTIK A 2026', 'cohort_year' => 2026]);
        $class2025 = ClassGroup::factory()->create(['name' => 'PTIK A 2025', 'cohort_year' => 2025]);
        $class2024 = ClassGroup::factory()->create(['name' => 'PTIK A 2024', 'cohort_year' => 2024]);
        $class2022 = ClassGroup::factory()->create(['name' => 'PTIK A 2022', 'cohort_year' => 2022]);
        $class2021 = ClassGroup::factory()->create(['name' => 'PTIK A 2021', 'cohort_year' => 2021]);
        $otherPeriod = Period::factory()->create(['name' => 'Ganjil 2024/2025', 'is_active' => false]);
        $classOtherOnly = ClassGroup::factory()->create(['name' => 'PTIK A 2020', 'cohort_year' => 2020]);

        $course2025 = Course::factory()->create(['name' => 'MK Semester Dua']);
        $course2022 = Course::factory()->create(['name' => 'MK Semester Delapan']);

        CourseOffering::factory()->for($this->period)->for($class2026)->create();
        CourseOffering::factory()->for($this->period)->for($class2025)->for($course2025)->create();
        CourseOffering::factory()->for($this->period)->for($class2024)->create();
        CourseOffering::factory()->for($this->period)->for($class2022)->for($course2022)->create();
        CourseOffering::factory()->for($this->period)->for($class2021)->create();
        CourseOffering::factory()->for($otherPeriod)->for($classOtherOnly)->create();

        $response = $this->actingAs($this->admin)->get(route('admin.teaching.index'))->assertOk();
        $labels = $response->viewData('semesterOptions')->pluck('label')->all();

        $this->assertSame([
            'Angkatan 2026',
            'Semester 2 (2025)',
            'Semester 4 (2024)',
            'Semester 8 (2022)',
            'Mengulang (2021)',
        ], $labels);

        $this->get(route('admin.teaching.index', ['semester' => '2']))
            ->assertOk()
            ->assertSee('MK Semester Dua')
            ->assertDontSee('MK Semester Delapan');

        $this->get(route('admin.teaching.index', ['semester' => '8']))
            ->assertOk()
            ->assertSee('MK Semester Delapan')
            ->assertDontSee('MK Semester Dua');

        $csv = $this->get(route('admin.teaching.export', ['semester' => '2']))
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString('MK Semester Dua', $csv);
        $this->assertStringNotContainsString('MK Semester Delapan', $csv);
    }

    public function test_teaching_load_summary_and_index_handle_soft_deleted_lecturer_and_zero_load_rekap(): void
    {
        $course = Course::factory()->create(['sks' => 3]);
        $offering = CourseOffering::factory()->for($this->period)->for($course)->create();
        $activeLecturer = $this->lecturerWithTarget('Dosen Aktif', 12, 16);
        $idleLecturer = $this->lecturerWithTarget('Dosen Belum Mengajar', 10, 14);
        $deletedLecturer = Lecturer::factory()->create(['name' => 'Dosen Terhapus']);

        TeachingAssignment::factory()->for($offering, 'courseOffering')->for($activeLecturer)->create(['role' => TeachingRole::Lead]);
        TeachingAssignment::factory()->for($offering, 'courseOffering')->for($deletedLecturer)->create(['role' => TeachingRole::Partner]);
        $deletedLecturer->delete();

        $summary = app(TeachingLoadService::class)->summary($this->period);
        $this->assertCount(1, $summary);
        $this->assertSame($activeLecturer->id, $summary->first()['lecturer']->id);
        $this->assertSame(12.0, $summary->first()['target']);
        $this->assertSame(16.0, $summary->first()['max']);

        $rekap = app(TeachingLoadService::class)->summary($this->period, includeZeroLoad: true)->keyBy('lecturer.id');
        $this->assertTrue($rekap->has($idleLecturer->id));
        $this->assertSame(0.0, $rekap[$idleLecturer->id]['assigned']);
        $this->assertSame(10.0, $rekap[$idleLecturer->id]['target']);

        $this->actingAs($this->admin)
            ->get(route('admin.teaching.index'))
            ->assertOk()
            ->assertSee('Dosen dihapus')
            ->assertSee('Dosen Belum Mengajar');
    }

    public function test_rebuild_mode_blocks_mass_delete_when_zero_assignments_can_be_filled(): void
    {
        $course = Course::factory()->create(['name' => 'Pengolahan Citra', 'sks' => 3]);
        $offering = CourseOffering::factory()->for($this->period)->for($course)->create();
        $unverified = Lecturer::factory()->unverified()->create(['name' => 'Dosen Belum Verifikasi']);
        $existing = TeachingAssignment::factory()->for($offering, 'courseOffering')->for($unverified)->create([
            'role' => TeachingRole::Lead,
            'is_locked' => false,
        ]);

        $previewResponse = $this->actingAs($this->admin)
            ->get(route('admin.teaching.allocation.preview', ['mode' => 'rebuild']))
            ->assertOk()
            ->assertDontSee('Terapkan Susunan Baru')
            ->assertSee('Susun Ulang dari Awal tidak dapat diterapkan');

        $plan = $previewResponse->viewData('plan');
        $this->assertSame([], $plan['assigns']);
        $this->assertSame(1, $plan['replaced_count']);

        $this->post(route('admin.teaching.allocation.apply'), [
            'fingerprint' => $plan['fingerprint'],
            'mode' => 'rebuild',
            'fill_partners' => 1,
        ])->assertSessionHasErrors('fingerprint');

        $this->assertNotNull($existing->fresh());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'teaching_assignment.reset_for_rebuild']);
    }

    public function test_lecturer_dropdown_displays_semester_sks_even_when_team_phases_are_pending(): void
    {
        $course = Course::factory()->create(['sks' => 3]);
        $offering = CourseOffering::factory()->for($this->period)->for($course)->create();
        $lead = $this->lecturerWithTarget('Dosen Tim Penuh', 12, 16);
        $partner = $this->lecturerWithTarget('Mitra Tim Penuh', 12, 16);

        TeachingAssignment::factory()->for($offering, 'courseOffering')->for($lead)->create([
            'role' => TeachingRole::Lead,
            'phase' => SessionPhase::Full,
        ]);
        TeachingAssignment::factory()->for($offering, 'courseOffering')->for($partner)->create([
            'role' => TeachingRole::Partner,
            'phase' => SessionPhase::Full,
        ]);

        $options = $this->actingAs($this->admin)
            ->get(route('admin.teaching.index'))
            ->assertOk()
            ->viewData('allLecturerOptions')
            ->keyBy('id');

        $this->assertStringContainsString('3/12 SKS', $options[$lead->id]['sks_info']);
        $this->assertStringContainsString('maks 16', $options[$lead->id]['sks_info']);
        $this->assertStringNotContainsString('0 SKS × pertemuan', $options[$lead->id]['sks_info']);
    }

    public function test_schema_badge_and_csv_handle_partner_only_and_multiple_leads_accurately(): void
    {
        $coursePartnerOnly = Course::factory()->create(['name' => 'MK Hanya Mitra']);
        $courseTwoLeads = Course::factory()->create(['name' => 'MK Dua Pengampu']);
        $offeringPartnerOnly = CourseOffering::factory()->for($this->period)->for($coursePartnerOnly)->create();
        $offeringTwoLeads = CourseOffering::factory()->for($this->period)->for($courseTwoLeads)->create();

        $partner = Lecturer::factory()->create(['name' => 'Mitra Sendirian']);
        $lead1 = Lecturer::factory()->create(['name' => 'Pengampu Satu']);
        $lead2 = Lecturer::factory()->create(['name' => 'Pengampu Dua']);

        TeachingAssignment::factory()->for($offeringPartnerOnly, 'courseOffering')->for($partner)->create([
            'role' => TeachingRole::Partner,
        ]);
        TeachingAssignment::factory()->for($offeringTwoLeads, 'courseOffering')->for($lead1)->create([
            'role' => TeachingRole::Lead,
        ]);
        TeachingAssignment::factory()->for($offeringTwoLeads, 'courseOffering')->for($lead2)->create([
            'role' => TeachingRole::Lead,
        ]);

        $this->actingAs($this->admin)
            ->get(route('admin.teaching.index'))
            ->assertOk()
            ->assertSee('Tanpa Pengampu (1)')
            ->assertSee('Pengampu Satu')
            ->assertSee('Pengampu Dua')
            ->assertSee('Team (2)');

        $csv = $this->get(route('admin.teaching.export'))
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString('Tanpa Pengampu (1)', $csv);
        $this->assertStringContainsString('Pengampu Satu; Pengampu Dua', $csv);
        $this->assertStringContainsString('Team (2)', $csv);
    }

    public function test_status_tab_counters_respect_search_keyword(): void
    {
        $courseMatch = Course::factory()->create(['name' => 'Pemrograman Paralel']);
        $courseOther = Course::factory()->create(['name' => 'Sistem Operasi']);
        $offeringMatch = CourseOffering::factory()->for($this->period)->for($courseMatch)->create();
        CourseOffering::factory()->for($this->period)->for($courseOther)->create();

        $lead = Lecturer::factory()->create();
        TeachingAssignment::factory()->for($offeringMatch, 'courseOffering')->for($lead)->create([
            'role' => TeachingRole::Lead,
        ]);

        $response = $this->actingAs($this->admin)
            ->get(route('admin.teaching.index', ['q' => 'Paralel']))
            ->assertOk();

        $this->assertSame(1, $response->viewData('totalCount'));
        $this->assertSame(1, $response->viewData('withLead'));
        $this->assertSame(0, $response->viewData('withoutLead'));
        $this->assertSame(1, $response->viewData('singleTeacherCount'));
        $this->assertSame(0, $response->viewData('teamTeacherCount'));
    }

    public function test_batch_store_skips_unchanged_without_fake_audit_log_and_reports_skipped_reasons(): void
    {
        $offeringUnchanged = CourseOffering::factory()->for($this->period)->create();
        $offeringLocked = CourseOffering::factory()->for($this->period)->create();
        $offeringEmpty = CourseOffering::factory()->for($this->period)->create();

        $lecturerA = Lecturer::factory()->create(['name' => 'Dosen A']);
        $lecturerB = Lecturer::factory()->create(['name' => 'Dosen B']);

        TeachingAssignment::factory()->for($offeringUnchanged, 'courseOffering')->for($lecturerA)->create([
            'role' => TeachingRole::Lead,
            'phase' => SessionPhase::Full,
        ]);
        TeachingAssignment::factory()->for($offeringLocked, 'courseOffering')->for($lecturerB)->create([
            'role' => TeachingRole::Lead,
            'phase' => SessionPhase::Full,
            'is_locked' => true,
        ]);

        $auditCountBefore = AuditLog::query()->count();

        // Semua terpilih tidak berubah / terkunci -> 0 berhasil, 0 audit log baru, toast warning menyebut alasan skip.
        $this->actingAs($this->admin)
            ->from(route('admin.teaching.index'))
            ->post(route('admin.teaching.batch'), [
                'offering_ids' => [$offeringUnchanged->id, $offeringLocked->id],
                'lecturer_id' => $lecturerA->id,
                'role' => TeachingRole::Lead->value,
                'phase' => SessionPhase::Full->value,
            ])
            ->assertRedirect(route('admin.teaching.index'))
            ->assertSessionHas('toast.type', 'warning');

        $toastWarning = session('toast');
        $this->assertSame('Tidak ada kelas yang diperbarui', $toastWarning['title']);
        $this->assertStringContainsString('1 kelas terkunci', $toastWarning['message']);
        $this->assertStringContainsString('1 kelas tidak berubah', $toastWarning['message']);
        $this->assertSame($auditCountBefore, AuditLog::query()->count());

        // Campuran 1 berhasil + 1 terkunci + 1 tidak berubah -> hanya 1 audit log baru dan toast success tetap menyebut skip.
        $this->from(route('admin.teaching.index'))
            ->post(route('admin.teaching.batch'), [
                'offering_ids' => [$offeringUnchanged->id, $offeringLocked->id, $offeringEmpty->id],
                'lecturer_id' => $lecturerA->id,
                'role' => TeachingRole::Lead->value,
                'phase' => SessionPhase::Full->value,
            ])
            ->assertRedirect(route('admin.teaching.index'))
            ->assertSessionHas('toast.type', 'success');

        $toastSuccess = session('toast');
        $this->assertStringContainsString('1 kelas berhasil ditugaskan', $toastSuccess['title']);
        $this->assertStringContainsString('1 kelas terkunci', $toastSuccess['message']);
        $this->assertStringContainsString('1 kelas tidak berubah', $toastSuccess['message']);
        $this->assertSame($auditCountBefore + 1, AuditLog::query()->count());
    }

    public function test_endpoints_redirect_safely_and_hide_auto_tabs_when_no_active_period(): void
    {
        CourseOffering::factory()->for($this->period)->create();
        $this->period->update(['is_active' => false]);

        $this->actingAs($this->admin)
            ->get(route('admin.teaching.index'))
            ->assertOk()
            ->assertSee('Belum ada semester aktif')
            ->assertDontSee('Bagi Beban Otomatis')
            ->assertDontSee('Atur Fase Pertemuan (UTS/UAS)');

        $this->get(route('admin.teaching.allocation.preview'))
            ->assertRedirect(route('admin.teaching.index'))
            ->assertSessionHas('error', 'Belum ada semester aktif.');

        $this->get(route('admin.teaching.phases.preview'))
            ->assertRedirect(route('admin.teaching.index'))
            ->assertSessionHas('error', 'Belum ada semester aktif.');

        $this->get(route('admin.teaching.export'))
            ->assertRedirect(route('admin.teaching.index'))
            ->assertSessionHas('error', 'Belum ada semester aktif.');
    }

    public function test_study_program_filter_deduplicates_abbreviation_and_full_name(): void
    {
        $ptikShort = ClassGroup::factory()->create(['name' => 'PTIK A 2025', 'study_program' => 'PTIK']);
        $ptikFull = ClassGroup::factory()->create(['name' => 'PTIK B 2025', 'study_program' => 'Pendidikan Teknik Informatika dan Komputer']);
        CourseOffering::factory()->for($this->period)->for($ptikShort)->create();
        CourseOffering::factory()->for($this->period)->for($ptikFull)->create();

        $studyPrograms = $this->actingAs($this->admin)
            ->get(route('admin.teaching.index'))
            ->assertOk()
            ->viewData('studyPrograms');

        $this->assertCount(1, $studyPrograms);
        $this->assertSame(
            'PTIK (Pend. Teknik Informatika dan Komputer)',
            $studyPrograms->first(),
        );
    }
}
