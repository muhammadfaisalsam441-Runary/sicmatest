<?php

namespace Tests\Feature\Admin;

use App\Models\Academic\Course;
use App\Models\Academic\CourseOffering;
use App\Models\Academic\Period;
use App\Models\Lecturer\Lecturer;
use App\Models\Lecturer\LecturerExpertise;
use App\Models\Lecturer\TeachingAssignment;
use App\Models\Scheduling\ScheduleSession;
use App\Models\Scheduling\ScheduleVersion;
use App\Models\User\User;
use App\Services\Academic\TeachingLoadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeachingAllocationTest extends TestCase
{
    use RefreshDatabase;

    private Period $period;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 11, 5)->setTime(9, 0));
        $this->period = Period::factory()->create();
        $this->admin = User::factory()->admin()->create();
    }

    private function lecturer(string $name, int $target, int $max): Lecturer
    {
        $lecturer = Lecturer::factory()->create(['name' => $name]);
        $lecturer->loadTargets()->create(['period_id' => $this->period->id, 'target_sks' => $target, 'max_sks' => $max]);

        return $lecturer;
    }

    private function assignment(Course $course, Lecturer $lecturer, bool $locked = false): TeachingAssignment
    {
        $offering = CourseOffering::factory()->for($this->period)->for($course)->create();

        return TeachingAssignment::factory()->for($offering, 'courseOffering')->for($lecturer)->create(['is_locked' => $locked]);
    }

    private function allowCourse(Lecturer $lecturer, Course $course): void
    {
        $lecturer->expertises()->create(['course_id' => $course->id, 'field' => LecturerExpertise::ADMIN_TEACHING]);
    }

    public function test_apply_balances_load_preserves_locks_and_prepares_a_schedule_draft(): void
    {
        $course = Course::factory()->create(['sks' => 3]);
        $donor = $this->lecturer('Dosen Beban Tinggi', 3, 6);
        $receiver = $this->lecturer('Dosen Penerima', 6, 6);
        $this->allowCourse($receiver, $course);
        $locked = $this->assignment($course, $donor, true);
        $first = $this->assignment($course, $donor);
        $second = $this->assignment($course, $donor);
        $official = ScheduleVersion::factory()->official()->for($this->period)->create();
        foreach ([$locked, $first, $second] as $assignment) {
            $session = ScheduleSession::factory()->for($official, 'version')->create(['course_offering_id' => $assignment->course_offering_id]);
            $session->lecturers()->attach($donor->id, ['role' => 'lead']);
            $session->participants()->attach($assignment->courseOffering->class_group_id);
        }

        $plan = $this->actingAs($this->admin)->get(route('admin.teaching.allocation.preview'))
            ->assertOk()->assertSee(['Perbandingan SKS Semester', 'Dosen Beban Tinggi', 'Dosen Penerima'])->viewData('plan');
        $this->assertCount(2, $plan['moves']);
        $this->assertSame($donor->id, $first->fresh()->lecturer_id);
        $this->post(route('admin.teaching.allocation.apply'), ['fingerprint' => $plan['fingerprint']])
            ->assertRedirect(route('admin.teaching.index'))->assertSessionHasNoErrors();

        $this->assertSame($donor->id, $locked->fresh()->lecturer_id);
        $this->assertSame($receiver->id, $first->fresh()->lecturer_id);
        $this->assertSame($receiver->id, $second->fresh()->lecturer_id);
        $summary = app(TeachingLoadService::class)->summary($this->period)->keyBy('lecturer.id');
        $this->assertSame(3.0, $summary[$donor->id]['assigned']);
        $this->assertSame(6.0, $summary[$receiver->id]['assigned']);
        $draft = ScheduleVersion::query()->findOrFail(session('allocation_draft'));
        $this->assertSame($official->id, $draft->based_on_version_id);
        $this->assertSame(3, $official->sessions()->whereHas('lecturers', fn ($query) => $query->where('lecturers.id', $donor->id))->count());
        $this->assertSame(2, $draft->sessions()->whereHas('lecturers', fn ($query) => $query->where('lecturers.id', $receiver->id))->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'teaching_assignment.reallocated', 'auditable_id' => $first->id]);
        $this->post(route('admin.teaching.allocation.apply'), ['fingerprint' => $plan['fingerprint']])->assertSessionHasErrors('fingerprint');
    }

    public function test_receivers_require_eligibility_active_verification_and_capacity(): void
    {
        $course = Course::factory()->create(['sks' => 3]);
        $donor = $this->lecturer('Dosen Sumber', 3, 3);
        $this->assignment($course, $donor);
        $this->assignment($course, $donor);
        $unqualified = $this->lecturer('Tanpa Keahlian', 3, 6);
        $otherPeriod = Period::factory()->create(['is_active' => false]);
        $otherOffering = CourseOffering::factory()->for($otherPeriod)->for($course)->create();
        TeachingAssignment::factory()->for($otherOffering, 'courseOffering')->for($unqualified)->create();
        $inactive = $this->lecturer('Nonaktif', 3, 6);
        $inactive->update(['is_active' => false]);
        $unverified = $this->lecturer('Belum Terverifikasi', 3, 6);
        $unverified->update(['profile_status' => 'unverified']);
        $full = $this->lecturer('Kapasitas Terbatas', 2, 2);
        $unknown = Lecturer::factory()->create();
        foreach ([$inactive, $unverified, $full, $unknown] as $lecturer) {
            $this->allowCourse($lecturer, $course);
        }

        $plan = $this->actingAs($this->admin)->get(route('admin.teaching.allocation.preview'))
            ->assertOk()->assertDontSee('Terapkan Pembagian Beban')->viewData('plan');
        $this->assertSame([], $plan['moves']);
        $this->assertNotEmpty($plan['warnings']);
        $this->assertSame(2, $donor->teachingAssignments()->count());
        $this->assertSame(1, $unqualified->teachingAssignments()->count());
    }

    public function test_a_dosen_already_in_the_same_team_cannot_receive_another_role(): void
    {
        $course = Course::factory()->create(['sks' => 3]);
        $donor = $this->lecturer('Pengampu', 3, 3);
        $partner = $this->lecturer('Mitra', 6, 9);
        $assignment = $this->assignment($course, $donor);
        TeachingAssignment::factory()->for($assignment->courseOffering, 'courseOffering')->for($partner)->create(['role' => 'partner']);
        $this->assignment($course, $donor, true);

        $plan = $this->actingAs($this->admin)->get(route('admin.teaching.allocation.preview'))->assertOk()->viewData('plan');
        $this->assertSame([], $plan['moves']);
    }

    public function test_changing_a_lock_after_preview_rejects_the_entire_proposal(): void
    {
        $course = Course::factory()->create(['sks' => 3]);
        $donor = $this->lecturer('Sumber', 3, 3);
        $receiver = $this->lecturer('Penerima', 3, 3);
        $this->allowCourse($receiver, $course);
        $this->assignment($course, $donor);
        $this->assignment($course, $donor);
        $plan = $this->actingAs($this->admin)->get(route('admin.teaching.allocation.preview'))->assertOk()->viewData('plan');
        TeachingAssignment::query()->whereKey($plan['moves'][0]['assignment_ids'])->update(['is_locked' => true]);

        $this->post(route('admin.teaching.allocation.apply'), ['fingerprint' => $plan['fingerprint']])->assertSessionHasErrors('fingerprint');
        $this->assertSame(0, $receiver->teachingAssignments()->count());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'teaching.balance_applied']);
    }

    public function test_multiple_phases_of_one_dosen_are_moved_and_counted_as_one_offering(): void
    {
        $course = Course::factory()->create(['sks' => 3]);
        $donor = $this->lecturer('Sumber', 3, 3);
        $receiver = $this->lecturer('Penerima', 3, 3);
        $this->allowCourse($receiver, $course);
        $assignment = $this->assignment($course, $donor);
        $assignment->update(['phase' => 'before_uts']);
        $otherPhase = TeachingAssignment::factory()->for($assignment->courseOffering, 'courseOffering')->for($donor)->create(['role' => 'partner', 'phase' => 'after_uts']);
        $this->assignment($course, $donor, true);

        $plan = $this->actingAs($this->admin)->get(route('admin.teaching.allocation.preview'))->assertOk()->viewData('plan');
        $this->assertCount(1, $plan['moves']);
        $this->assertCount(2, $plan['moves'][0]['assignment_ids']);
        $this->post(route('admin.teaching.allocation.apply'), ['fingerprint' => $plan['fingerprint']])->assertSessionHasNoErrors();
        $this->assertSame($receiver->id, $assignment->fresh()->lecturer_id);
        $this->assertSame($receiver->id, $otherPhase->fresh()->lecturer_id);
    }

    public function test_excluded_source_course_prevents_lecturer_from_receiving_load(): void
    {
        $course = Course::factory()->create(['sks' => 3]);
        $donor = $this->lecturer('Donor Overload', 3, 3);
        $receiver = $this->lecturer('Calon Penerima Dikecualikan', 6, 9);
        $this->assignment($course, $donor);
        $this->assignment($course, $donor);
        // Calon penerima punya penugasan tercatat pada MK ini, namun dikecualikan admin.
        $this->assignment($course, $receiver);
        $receiver->expertises()->create(['course_id' => $course->id, 'field' => LecturerExpertise::ADMIN_EXCLUDED]);

        $plan = $this->actingAs($this->admin)->get(route('admin.teaching.allocation.preview'))
            ->assertOk()
            ->viewData('plan');

        $this->assertSame([], $plan['moves']);
    }

    public function test_trims_excess_partner_to_enforce_max_two_lecturers_by_load_priority(): void
    {
        $course = Course::factory()->create(['sks' => 3]);
        $extraCourse = Course::factory()->create(['sks' => 6]);
        $lead = $this->lecturer('Pengampu Utama', 3, 6);
        $heavyPartner = $this->lecturer('Mitra Beban Tinggi', 6, 6);
        $lightPartner = $this->lecturer('Mitra Kekurangan Beban', 6, 9);

        // Mitra Beban Tinggi sudah punya 6 SKS + 3 SKS = 9 SKS (melebihi max 6); Mitra Kekurangan hanya 3 SKS (di bawah target 6).
        $this->assignment($extraCourse, $heavyPartner);

        $offering = CourseOffering::factory()->for($this->period)->for($course)->create();
        TeachingAssignment::factory()->for($offering, 'courseOffering')->for($lead)->create(['role' => 'lead']);
        $keep = TeachingAssignment::factory()->for($offering, 'courseOffering')->for($lightPartner)->create(['role' => 'partner']);
        $drop = TeachingAssignment::factory()->for($offering, 'courseOffering')->for($heavyPartner)->create(['role' => 'partner']);

        $official = ScheduleVersion::factory()->official()->for($this->period)->create();
        $session = ScheduleSession::factory()->for($official, 'version')->create(['course_offering_id' => $offering->id]);
        $session->lecturers()->attach([
            $lead->id => ['role' => 'lead'],
            $lightPartner->id => ['role' => 'partner'],
            $heavyPartner->id => ['role' => 'partner'],
        ]);
        $session->participants()->attach($offering->class_group_id);

        $plan = $this->actingAs($this->admin)->get(route('admin.teaching.allocation.preview'))
            ->assertOk()
            ->assertSee(['Usulan perampingan tim (maks. 1 Pengampu + 1 Mitra)', 'Mitra Beban Tinggi'])
            ->viewData('plan');

        $this->assertCount(1, $plan['trims']);
        $this->assertSame($heavyPartner->id, $plan['trims'][0]['lecturer_id']);

        $this->post(route('admin.teaching.allocation.apply'), ['fingerprint' => $plan['fingerprint']])
            ->assertRedirect(route('admin.teaching.index'))
            ->assertSessionHasNoErrors();

        $this->assertNull($drop->fresh());
        $this->assertNotNull($keep->fresh());
        $this->assertDatabaseHas('audit_logs', ['action' => 'teaching_assignment.trimmed', 'auditable_id' => $drop->id]);

        $draft = ScheduleVersion::query()->findOrFail(session('allocation_draft'));
        $this->assertSame(
            [$lead->id, $lightPartner->id],
            $draft->sessions()->sole()->lecturers()->orderBy('lecturers.id')->pluck('lecturers.id')->sort()->values()->all(),
        );
    }

    public function test_trim_respects_locked_partner_and_excluded_course_tie_breaker(): void
    {
        $course = Course::factory()->create(['sks' => 3]);
        $lead = $this->lecturer('Pengampu', 3, 6);
        $excludedPartner = $this->lecturer('Mitra Dikecualikan', 3, 6);
        $regularPartner = $this->lecturer('Mitra Biasa', 3, 6);
        $excludedPartner->expertises()->create(['course_id' => $course->id, 'field' => LecturerExpertise::ADMIN_EXCLUDED]);

        $offering1 = CourseOffering::factory()->for($this->period)->for($course)->create();
        TeachingAssignment::factory()->for($offering1, 'courseOffering')->for($lead)->create(['role' => 'lead']);
        $keepExcludedTie = TeachingAssignment::factory()->for($offering1, 'courseOffering')->for($regularPartner)->create(['role' => 'partner']);
        $dropExcludedTie = TeachingAssignment::factory()->for($offering1, 'courseOffering')->for($excludedPartner)->create(['role' => 'partner']);

        // Penawaran kedua: kedua mitra terkunci sehingga dilewati dengan peringatan.
        $offering2 = CourseOffering::factory()->for($this->period)->for($course)->create();
        TeachingAssignment::factory()->for($offering2, 'courseOffering')->for($lead)->create(['role' => 'lead']);
        TeachingAssignment::factory()->for($offering2, 'courseOffering')->for($regularPartner)->create(['role' => 'partner', 'is_locked' => true]);
        TeachingAssignment::factory()->for($offering2, 'courseOffering')->for($excludedPartner)->create(['role' => 'partner', 'is_locked' => true]);

        $plan = $this->actingAs($this->admin)->get(route('admin.teaching.allocation.preview'))
            ->assertOk()
            ->viewData('plan');

        $this->assertCount(1, $plan['trims']);
        $this->assertSame([$dropExcludedTie->id], $plan['trims'][0]['assignment_ids']);
        $this->assertNotNull($keepExcludedTie->fresh());
        $this->assertStringContainsString('semuanya terkunci', implode(' ', $plan['warnings']));
    }

    public function test_trims_excess_lead_when_offering_has_two_leads_and_one_partner_in_preview_and_apply(): void
    {
        $course = Course::factory()->create(['sks' => 3]);
        $extraCourse = Course::factory()->create(['sks' => 6]);
        $heavyLead = $this->lecturer('Pengampu Beban Tinggi', 6, 6);
        $lightLead = $this->lecturer('Pengampu Beban Ringan', 6, 9);
        $partner = $this->lecturer('Mitra Tetap', 3, 6);

        // Pengampu Beban Tinggi sudah punya 6 SKS + 3 SKS = 9 SKS (melebihi max 6); Pengampu Beban Ringan baru 3 SKS.
        $this->assignment($extraCourse, $heavyLead, true);

        $offering = CourseOffering::factory()->for($this->period)->for($course)->create();
        $keepLead = TeachingAssignment::factory()->for($offering, 'courseOffering')->for($lightLead)->create(['role' => 'lead']);
        $dropLead = TeachingAssignment::factory()->for($offering, 'courseOffering')->for($heavyLead)->create(['role' => 'lead']);
        $keepPartner = TeachingAssignment::factory()->for($offering, 'courseOffering')->for($partner)->create(['role' => 'partner']);

        $official = ScheduleVersion::factory()->official()->for($this->period)->create();
        $session = ScheduleSession::factory()->for($official, 'version')->create(['course_offering_id' => $offering->id]);
        $session->lecturers()->attach([
            $lightLead->id => ['role' => 'lead'],
            $heavyLead->id => ['role' => 'lead'],
            $partner->id => ['role' => 'partner'],
        ]);
        $session->participants()->attach($offering->class_group_id);

        $plan = $this->actingAs($this->admin)->get(route('admin.teaching.allocation.preview'))
            ->assertOk()
            ->assertSee('Pengampu Beban Tinggi')
            ->viewData('plan');

        $this->assertCount(1, $plan['trims']);
        $this->assertSame($heavyLead->id, $plan['trims'][0]['lecturer_id']);
        $this->assertSame('Pengampu', $plan['trims'][0]['role']);
        $this->assertSame([$dropLead->id], $plan['trims'][0]['assignment_ids']);

        $this->post(route('admin.teaching.allocation.apply'), ['fingerprint' => $plan['fingerprint']])
            ->assertRedirect(route('admin.teaching.index'))
            ->assertSessionHasNoErrors();

        $this->assertNull($dropLead->fresh());
        $this->assertNotNull($keepLead->fresh());
        $this->assertNotNull($keepPartner->fresh());
        $this->assertDatabaseHas('audit_logs', ['action' => 'teaching_assignment.trimmed', 'auditable_id' => $dropLead->id]);

        $draft = ScheduleVersion::query()->findOrFail(session('allocation_draft'));
        $expectedIds = [$lightLead->id, $partner->id];
        sort($expectedIds);
        $this->assertSame(
            $expectedIds,
            $draft->sessions()->sole()->lecturers()->pluck('lecturers.id')->sort()->values()->all(),
        );
    }

    public function test_two_leads_without_partner_is_not_trimmed(): void
    {
        $course = Course::factory()->create(['sks' => 3]);
        $extraCourse = Course::factory()->create(['sks' => 6]);
        $heavyLead = $this->lecturer('Pengampu Satu', 6, 6);
        $lightLead = $this->lecturer('Pengampu Dua', 6, 9);
        $this->assignment($extraCourse, $heavyLead, true);

        $offering = CourseOffering::factory()->for($this->period)->for($course)->create();
        $first = TeachingAssignment::factory()->for($offering, 'courseOffering')->for($heavyLead)->create(['role' => 'lead']);
        $second = TeachingAssignment::factory()->for($offering, 'courseOffering')->for($lightLead)->create(['role' => 'lead']);

        $plan = $this->actingAs($this->admin)->get(route('admin.teaching.allocation.preview'))
            ->assertOk()
            ->viewData('plan');

        $this->assertSame([], $plan['trims']);
        $this->assertNotNull($first->fresh());
        $this->assertNotNull($second->fresh());
    }

    public function test_locked_leads_with_partner_emit_warning_and_are_not_trimmed(): void
    {
        $course = Course::factory()->create(['sks' => 3]);
        $leadA = $this->lecturer('Pengampu Terkunci A', 3, 6);
        $leadB = $this->lecturer('Pengampu Terkunci B', 3, 6);
        $partner = $this->lecturer('Mitra Terkait', 3, 6);

        $offering = CourseOffering::factory()->for($this->period)->for($course)->create();
        $first = TeachingAssignment::factory()->for($offering, 'courseOffering')->for($leadA)->create(['role' => 'lead', 'is_locked' => true]);
        $second = TeachingAssignment::factory()->for($offering, 'courseOffering')->for($leadB)->create(['role' => 'lead', 'is_locked' => true]);
        $third = TeachingAssignment::factory()->for($offering, 'courseOffering')->for($partner)->create(['role' => 'partner']);

        $plan = $this->actingAs($this->admin)->get(route('admin.teaching.allocation.preview'))
            ->assertOk()
            ->viewData('plan');

        $this->assertSame([], $plan['trims']);
        $warnings = implode(' ', $plan['warnings']);
        $this->assertStringContainsString('pengampu', $warnings);
        $this->assertStringContainsString('semuanya terkunci', $warnings);
        $this->assertNotNull($first->fresh());
        $this->assertNotNull($second->fresh());
        $this->assertNotNull($third->fresh());
    }

    public function test_keti_cannot_preview_or_apply_allocation(): void
    {
        $this->actingAs(User::factory()->approvedKeti()->create())
            ->get(route('admin.teaching.allocation.preview'))->assertForbidden();
        $this->post(route('admin.teaching.allocation.apply'), ['fingerprint' => str_repeat('a', 64)])->assertForbidden();
    }

    public function test_auto_assigns_lead_and_partner_for_empty_offerings_from_expertises_and_load_targets(): void
    {
        $course = Course::factory()->create(['name' => 'Basis Data', 'sks' => 3]);
        $leadCandidate = $this->lecturer('Dosen Kandidat Pengampu', 6, 9);
        $partnerCandidate = $this->lecturer('Dosen Kandidat Mitra', 3, 6);
        $excludedCandidate = $this->lecturer('Dosen Dikecualikan', 6, 9);
        $fullCandidate = $this->lecturer('Dosen Penuh', 2, 2);

        $this->allowCourse($leadCandidate, $course);
        $this->allowCourse($partnerCandidate, $course);
        $this->allowCourse($fullCandidate, $course);
        $excludedCandidate->expertises()->create([
            'course_id' => $course->id,
            'field' => LecturerExpertise::ADMIN_EXCLUDED,
        ]);

        $offering = CourseOffering::factory()->for($this->period)->for($course)->create();

        $plan = $this->actingAs($this->admin)
            ->get(route('admin.teaching.allocation.preview'))
            ->assertOk()
            ->assertSee('Usulan penugasan awal (kelas belum memiliki dosen)')
            ->assertSee('Terapkan Pembagian Beban')
            ->viewData('plan');

        expect($plan['assigns'])->toHaveCount(2);

        $this->post(route('admin.teaching.allocation.apply'), ['fingerprint' => $plan['fingerprint']])
            ->assertRedirect(route('admin.teaching.index'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('teaching_assignments', [
            'course_offering_id' => $offering->id,
            'lecturer_id' => $leadCandidate->id,
            'role' => 'lead',
        ]);
        $this->assertDatabaseHas('teaching_assignments', [
            'course_offering_id' => $offering->id,
            'lecturer_id' => $partnerCandidate->id,
            'role' => 'partner',
        ]);
        $this->assertDatabaseMissing('teaching_assignments', [
            'course_offering_id' => $offering->id,
            'lecturer_id' => $excludedCandidate->id,
        ]);
        $this->assertDatabaseMissing('teaching_assignments', [
            'course_offering_id' => $offering->id,
            'lecturer_id' => $fullCandidate->id,
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'teaching_assignment.auto_assigned']);

        // Fingerprint lama harus ditolak setelah penugasan diterapkan.
        $this->post(route('admin.teaching.allocation.apply'), ['fingerprint' => $plan['fingerprint']])
            ->assertSessionHasErrors('fingerprint');
    }

    public function test_empty_offerings_without_eligible_capacity_emit_warning_and_helpful_message(): void
    {
        $course = Course::factory()->create(['name' => 'Statistika Lanjut', 'sks' => 3]);
        CourseOffering::factory()->for($this->period)->for($course)->create();

        $plan = $this->actingAs($this->admin)
            ->get(route('admin.teaching.allocation.preview'))
            ->assertOk()
            ->assertDontSee('Terapkan Pembagian Beban')
            ->assertSee('Terdapat 1 penawaran kelas yang belum memiliki dosen pengampu')
            ->viewData('plan');

        expect($plan['assigns'])->toBe([])
            ->and($plan['warnings'])->not->toBeEmpty();
    }
}
