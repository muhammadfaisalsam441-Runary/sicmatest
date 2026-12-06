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
use App\Models\Lecturer\LecturerLoadTarget;
use App\Models\Lecturer\TeachingAssignment;
use App\Models\User\User;
use App\Services\Academic\OfferingGeneratorService;
use Database\Seeders\AcademicSeeder;
use Database\Seeders\GenapCourseCatalogSeeder;
use Database\Seeders\LecturerExpertiseSeeder;
use Database\Seeders\LecturerRosterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfferingAutomationTest extends TestCase
{
    use RefreshDatabase;

    public function test_course_infer_from_code_recognizes_unm_jtik_curriculum_patterns(): void
    {
        expect(Course::inferFromCode('25B09CKP03114'))->toBe([
            'curriculum' => '2025',
            'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
            'semester' => 1,
        ]);

        expect(Course::inferFromCode('25B10CKP03101'))->toBe([
            'curriculum' => '2025',
            'study_program' => 'Teknik Komputer',
            'semester' => 1,
        ]);

        expect(Course::inferFromCode('21B33C307'))->toBe([
            'curriculum' => '2021',
            'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
            'semester' => 3,
        ]);

        expect(Course::inferFromCode('21B01C506'))->toBe([
            'curriculum' => '2021',
            'study_program' => 'Teknik Komputer',
            'semester' => 5,
        ]);

        expect(Course::inferFromCode('14B33C203'))->toBe([
            'curriculum' => '2014',
            'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
            'semester' => 2,
        ]);
    }

    public function test_generate_from_curriculum_matches_prodi_track_curriculum_and_excludes_repeat_classes(): void
    {
        $period = Period::factory()->create([
            'name' => 'Ganjil 2026/2027',
            'start_date' => '2026-09-01',
            'end_date' => '2027-01-15',
            'is_active' => true,
        ]);

        $ptik2026 = ClassGroup::factory()->create([
            'name' => 'PTIK A 2026',
            'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
            'cohort_year' => 2026,
            'is_active' => true,
        ]);
        $tekomEs2024 = ClassGroup::factory()->create([
            'name' => 'TEKOM ES-A 2024',
            'study_program' => 'Teknik Komputer',
            'cohort_year' => 2024,
            'is_active' => true,
        ]);
        $tekomPilihan2024 = ClassGroup::factory()->create([
            'name' => 'TEKOM Pilihan A 2024',
            'study_program' => 'Teknik Komputer',
            'cohort_year' => 2024,
            'is_active' => true,
        ]);
        $repeatClass = ClassGroup::factory()->create([
            'name' => 'PTIK ULANG 2025',
            'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
            'cohort_year' => 2025,
            'is_active' => true,
        ]);
        $repeatShort = ClassGroup::factory()->create([
            'name' => 'PTIK U 21',
            'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
            'cohort_year' => 2025,
            'is_active' => true,
        ]);

        $course2025 = Course::factory()->create([
            'code' => '25B09CKP03114',
            'name' => 'Algoritma dan Pemrograman Dasar',
            'sks' => 3,
            'curriculum' => '2025',
            'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
            'semester' => 1,
            'track' => 'regular',
        ]);
        $courseLegacy2021 = Course::factory()->create([
            'code' => '21B33C101',
            'name' => 'Algoritma Lama',
            'sks' => 3,
            'curriculum' => '2021',
            'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
            'semester' => 1,
            'track' => 'regular',
        ]);
        $courseEsCore = Course::factory()->create([
            'code' => '21B01C501',
            'name' => 'Metodologi Penelitian',
            'sks' => 2,
            'curriculum' => '2021',
            'study_program' => 'Teknik Komputer',
            'semester' => 5,
            'track' => 'regular',
        ]);
        $courseEsSpec = Course::factory()->create([
            'code' => '21B01C506',
            'name' => 'Pemrosesan Sinyal',
            'sks' => 2,
            'curriculum' => '2021',
            'study_program' => 'Teknik Komputer',
            'semester' => 5,
            'track' => 'es',
        ]);
        $courseJdfSpec = Course::factory()->create([
            'code' => '21B01C513',
            'name' => 'Kriptografi',
            'sks' => 3,
            'curriculum' => '2021',
            'study_program' => 'Teknik Komputer',
            'semester' => 5,
            'track' => 'jdf',
        ]);
        $coursePilihan = Course::factory()->create([
            'code' => '21B01C519',
            'name' => 'Interaksi Manusia dan Komputer',
            'sks' => 2,
            'curriculum' => '2021',
            'study_program' => 'Teknik Komputer',
            'semester' => 5,
            'track' => 'pilihan',
        ]);

        $service = app(OfferingGeneratorService::class);
        $firstRun = $service->generateFromCurriculum($period);

        expect($firstRun['created'])->toBe(4)
            ->and($firstRun['classes_covered'])->toBe(3);

        $this->assertDatabaseHas('course_offerings', [
            'period_id' => $period->id,
            'course_id' => $course2025->id,
            'class_group_id' => $ptik2026->id,
        ]);
        $this->assertDatabaseMissing('course_offerings', [
            'period_id' => $period->id,
            'course_id' => $courseLegacy2021->id,
            'class_group_id' => $ptik2026->id,
        ]);
        $this->assertDatabaseHas('course_offerings', [
            'period_id' => $period->id,
            'course_id' => $courseEsCore->id,
            'class_group_id' => $tekomEs2024->id,
        ]);
        $this->assertDatabaseHas('course_offerings', [
            'period_id' => $period->id,
            'course_id' => $courseEsSpec->id,
            'class_group_id' => $tekomEs2024->id,
        ]);
        $this->assertDatabaseMissing('course_offerings', [
            'period_id' => $period->id,
            'course_id' => $courseJdfSpec->id,
            'class_group_id' => $tekomEs2024->id,
        ]);
        $this->assertDatabaseHas('course_offerings', [
            'period_id' => $period->id,
            'course_id' => $coursePilihan->id,
            'class_group_id' => $tekomPilihan2024->id,
        ]);
        $this->assertDatabaseMissing('course_offerings', [
            'period_id' => $period->id,
            'class_group_id' => $repeatClass->id,
        ]);
        $this->assertDatabaseMissing('course_offerings', [
            'period_id' => $period->id,
            'class_group_id' => $repeatShort->id,
        ]);

        $secondRun = $service->generateFromCurriculum($period);
        expect($secondRun['created'])->toBe(0)
            ->and($secondRun['skipped'])->toBe(4);
    }

    public function test_copy_from_period_shifts_cohort_and_copies_at_most_two_lecturers(): void
    {
        $source = Period::factory()->create([
            'name' => 'Ganjil 2026/2027',
            'start_date' => '2026-09-01',
            'end_date' => '2027-01-15',
            'is_active' => false,
        ]);
        $target = Period::factory()->create([
            'name' => 'Ganjil 2027/2028',
            'start_date' => '2027-09-01',
            'end_date' => '2028-01-15',
            'is_active' => true,
        ]);

        $oldClass = ClassGroup::factory()->create([
            'name' => 'PTIK A 2026',
            'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
            'cohort_year' => 2026,
            'is_active' => true,
        ]);
        $newClass = ClassGroup::factory()->create([
            'name' => 'PTIK A 2027',
            'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
            'cohort_year' => 2027,
            'is_active' => true,
        ]);

        $course = Course::factory()->create(['code' => '25B09CKP03114', 'name' => 'Algoritma']);
        $offering = CourseOffering::create([
            'period_id' => $source->id,
            'course_id' => $course->id,
            'class_group_id' => $oldClass->id,
        ]);

        $lead = Lecturer::factory()->create();
        $partner1 = Lecturer::factory()->create();
        $partner2 = Lecturer::factory()->create();

        TeachingAssignment::create([
            'course_offering_id' => $offering->id,
            'lecturer_id' => $lead->id,
            'role' => TeachingRole::Lead,
            'phase' => SessionPhase::BeforeUts,
        ]);
        TeachingAssignment::create([
            'course_offering_id' => $offering->id,
            'lecturer_id' => $partner1->id,
            'role' => TeachingRole::Partner,
            'phase' => SessionPhase::AfterUts,
        ]);
        TeachingAssignment::create([
            'course_offering_id' => $offering->id,
            'lecturer_id' => $partner2->id,
            'role' => TeachingRole::Partner,
            'phase' => SessionPhase::AfterUts,
        ]);

        $result = app(OfferingGeneratorService::class)->copyFromPeriod($source, $target, true, true);

        expect($result['created'])->toBe(1)
            ->and($result['lecturers_copied'])->toBe(2)
            ->and($result['unmatched_classes'])->toBe([]);

        $copied = CourseOffering::query()
            ->where('period_id', $target->id)
            ->where('course_id', $course->id)
            ->where('class_group_id', $newClass->id)
            ->firstOrFail();

        expect($copied->teachingAssignments()->count())->toBe(2);
    }

    public function test_admin_can_create_bulk_and_single_offerings_and_open_new_semester_with_auto_offerings(): void
    {
        $this->withoutVite();
        $admin = User::factory()->admin()->create();

        $oldPeriod = Period::factory()->create([
            'name' => 'Genap 2026/2027',
            'start_date' => '2027-02-02',
            'end_date' => '2027-06-20',
            'is_active' => true,
        ]);
        $oldPeriod->timeSlots()->create(['label' => 'I', 'start_minute' => 450, 'end_minute' => 500]);

        $classA = ClassGroup::factory()->create([
            'name' => 'PTIK A 2027',
            'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
            'cohort_year' => 2027,
            'is_active' => true,
        ]);
        $classRepeat = ClassGroup::factory()->create([
            'name' => 'PTIK ULANG 2025',
            'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
            'cohort_year' => 2025,
            'is_active' => true,
        ]);

        $courseAuto = Course::factory()->create([
            'code' => '25B09CKP03114',
            'name' => 'Algoritma',
            'curriculum' => '2025',
            'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
            'semester' => 1,
            'track' => 'regular',
        ]);
        $courseExtra = Course::factory()->create([
            'code' => '21B33C307',
            'name' => 'Keamanan Komputer',
            'curriculum' => '2021',
            'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
            'semester' => 3,
            'track' => 'regular',
        ]);

        // Buka semester baru Ganjil 2027/2028 + salin slot + generate penawaran otomatis
        $this->actingAs($admin)
            ->post(route('admin.academic.periods.store'), [
                'name' => 'Ganjil 2027/2028',
                'start_date' => '2027-09-01',
                'end_date' => '2028-01-15',
                'copy_time_slots' => '1',
                'auto_generate_offerings' => '1',
                'activate_now' => '1',
            ])
            ->assertRedirect(route('admin.academic.index', ['tab' => 'penawaran']));

        $newPeriod = Period::query()->where('name', 'Ganjil 2027/2028')->firstOrFail();
        expect($newPeriod->is_active)->toBeTrue()
            ->and($oldPeriod->fresh()->is_active)->toBeFalse()
            ->and($newPeriod->timeSlots()->count())->toBe(1);

        $this->assertDatabaseHas('course_offerings', [
            'period_id' => $newPeriod->id,
            'course_id' => $courseAuto->id,
            'class_group_id' => $classA->id,
        ]);

        // Tambah massal multi-kelas x multi-MK untuk pengecualian / mengulang
        $this->actingAs($admin)
            ->post(route('admin.academic.offerings.store'), [
                'form' => 'offering-bulk',
                'period_id' => $newPeriod->id,
                'course_ids' => [$courseAuto->id, $courseExtra->id],
                'class_group_ids' => [$classRepeat->id],
            ])
            ->assertRedirect(route('admin.academic.index', ['tab' => 'penawaran']));

        $this->assertDatabaseHas('course_offerings', [
            'period_id' => $newPeriod->id,
            'course_id' => $courseAuto->id,
            'class_group_id' => $classRepeat->id,
        ]);
        $this->assertDatabaseHas('course_offerings', [
            'period_id' => $newPeriod->id,
            'course_id' => $courseExtra->id,
            'class_group_id' => $classRepeat->id,
        ]);

        // Kompatibilitas mundur input tunggal tetap bekerja
        $this->actingAs($admin)
            ->post(route('admin.academic.offerings.store'), [
                'form' => 'offering-new',
                'period_id' => $newPeriod->id,
                'course_id' => $courseExtra->id,
                'class_group_id' => $classA->id,
            ])
            ->assertRedirect(route('admin.academic.index', ['tab' => 'penawaran']));

        $this->assertDatabaseHas('course_offerings', [
            'period_id' => $newPeriod->id,
            'course_id' => $courseExtra->id,
            'class_group_id' => $classA->id,
        ]);

        // Aktifkan kembali semester lama
        $this->actingAs($admin)
            ->post(route('admin.academic.periods.activate', $oldPeriod))
            ->assertRedirect(route('admin.academic.index', ['tab' => 'semester']));

        expect($oldPeriod->fresh()->is_active)->toBeTrue()
            ->and($newPeriod->fresh()->is_active)->toBeFalse();
    }

    public function test_genap_course_catalog_seeder_loads_146_active_courses_without_duplicates_and_enables_genap_offering_generation(): void
    {
        $this->seed([AcademicSeeder::class, GenapCourseCatalogSeeder::class]);

        expect(Course::query()->count())->toBe(146)
            ->and(Course::query()->distinct('code')->count('code'))->toBe(146);

        // Menjalankan seeder ulang bersifat idempoten dan tidak menggandakan data.
        $this->seed(GenapCourseCatalogSeeder::class);
        expect(Course::query()->count())->toBe(146);

        // Tidak ada kurikulum lama (2014/2018 atau Smt 1 Kur. 2021) atau nama MK dobel per prodi pada daftar aktif.
        $legacyActiveCount = Course::query()
            ->where(function ($query): void {
                $query->whereIn('curriculum', ['2014', '2018'])
                    ->orWhere(function ($subQuery): void {
                        $subQuery->where('curriculum', '2021')->where('semester', 1);
                    });
            })
            ->count();

        $duplicateNameGroups = Course::query()->get()
            ->groupBy(fn (Course $course): string => Str::lower(Str::squish($course->name)).'|'.($course->study_program ?? ''))
            ->filter(fn ($group): bool => $group->count() > 1);

        expect($legacyActiveCount)->toBe(0)
            ->and($duplicateNameGroups->count())->toBe(0);

        // 8 MK Semester 6 yang di Ganjil hanya ada di kelas mengulang kini memiliki track yang benar.
        expect(Course::query()->whereIn('code', ['21B01C601', '21B01C604'])->pluck('track')->unique()->all())->toBe(['es'])
            ->and(Course::query()->whereIn('code', ['21B01C608', '21B01C609', '21B01C611'])->pluck('track')->unique()->all())->toBe(['sc'])
            ->and(Course::query()->whereIn('code', ['21B01C615', '21B01C617'])->pluck('track')->unique()->all())->toBe(['jdf'])
            ->and(Course::query()->where('code', '21B33C614')->value('track'))->toBe('pilihan');

        $genapPeriod = Period::factory()->create([
            'name' => 'Genap 2026/2027',
            'start_date' => '2027-02-01',
            'end_date' => '2027-06-30',
            'is_active' => false,
        ]);

        $preview = app(OfferingGeneratorService::class)->previewFromCurriculum($genapPeriod);

        expect($preview['target_semesters'])->toBe([2, 4, 6])
            ->and($preview['new_count'])->toBeGreaterThan(0);

        $buckets = collect($preview['by_semester'])
            ->mapWithKeys(fn (array $row): array => [$row['semester'].'|'.$row['prodi'] => $row])
            ->all();

        expect($buckets)->toHaveKeys([
            '2|Pendidikan Teknik Informatika dan Komputer',
            '2|Teknik Komputer',
            '4|Pendidikan Teknik Informatika dan Komputer',
            '4|Teknik Komputer',
            '6|Pendidikan Teknik Informatika dan Komputer',
            '6|Teknik Komputer',
        ]);

        // Pastikan tidak ada MK kurikulum lama dan konsentrasi TEKOM tidak bercampur.
        $legacyCourseIds = Course::withTrashed()->whereIn('curriculum', ['2014', '2018'])->pluck('id')->all();
        $tekomEsClass = ClassGroup::query()->where('name', 'TEKOM ES-A 2024')->firstOrFail();
        $tekomEsCourseIds = collect($preview['pairs'])
            ->where('class_group_id', $tekomEsClass->id)
            ->pluck('course_id')
            ->all();
        $tekomEsCourses = Course::query()->whereIn('id', $tekomEsCourseIds)->get();

        expect(collect($preview['pairs'])->whereIn('course_id', $legacyCourseIds)->count())->toBe(0)
            ->and($tekomEsCourses->where('track', 'es')->count())->toBe(6)
            ->and($tekomEsCourses->whereIn('track', ['sc', 'jdf', 'pilihan'])->count())->toBe(0);
    }

    public function test_courses_tab_counts_offerings_only_for_active_period(): void
    {
        $this->withoutVite();
        $admin = User::factory()->admin()->create();

        $ganjil = Period::factory()->create([
            'name' => 'Ganjil 2026/2027',
            'start_date' => '2026-09-01',
            'end_date' => '2027-01-15',
            'is_active' => true,
        ]);
        $genap = Period::factory()->create([
            'name' => 'Genap 2026/2027',
            'start_date' => '2027-02-01',
            'end_date' => '2027-06-30',
            'is_active' => false,
        ]);

        $class = ClassGroup::factory()->create([
            'name' => 'PTIK A 2026',
            'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
            'cohort_year' => 2026,
            'is_active' => true,
        ]);

        $ganjilCourse = Course::factory()->create([
            'code' => '25B09CKP03114',
            'name' => 'Algoritma dan Pemrograman Dasar',
            'curriculum' => '2025',
            'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
            'semester' => 1,
            'track' => 'regular',
        ]);
        $genapCourse = Course::factory()->create([
            'code' => '21B33C205',
            'name' => 'Basis Data',
            'curriculum' => '2021',
            'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
            'semester' => 2,
            'track' => 'regular',
        ]);

        CourseOffering::create([
            'period_id' => $ganjil->id,
            'course_id' => $ganjilCourse->id,
            'class_group_id' => $class->id,
        ]);
        CourseOffering::create([
            'period_id' => $genap->id,
            'course_id' => $genapCourse->id,
            'class_group_id' => $class->id,
        ]);

        $responseGanjil = $this->actingAs($admin)
            ->get(route('admin.academic.index', ['tab' => 'mata-kuliah']))
            ->assertOk()
            ->assertSee('Aktif Ditawarkan (1)')
            ->assertSee('Belum Ditawarkan (1)');

        $coursesGanjil = $responseGanjil->viewData('courses')->keyBy('id');
        expect((int) $coursesGanjil[$ganjilCourse->id]->active_offerings_count)->toBe(1)
            ->and((int) $coursesGanjil[$ganjilCourse->id]->offerings_count)->toBe(1)
            ->and((int) $coursesGanjil[$genapCourse->id]->active_offerings_count)->toBe(0)
            ->and((int) $coursesGanjil[$genapCourse->id]->offerings_count)->toBe(1);

        $ganjil->update(['is_active' => false]);
        $genap->update(['is_active' => true]);

        $responseGenap = $this->actingAs($admin)
            ->get(route('admin.academic.index', ['tab' => 'mata-kuliah']))
            ->assertOk()
            ->assertSee('Aktif Ditawarkan (1)')
            ->assertSee('Belum Ditawarkan (1)');

        $coursesGenap = $responseGenap->viewData('courses')->keyBy('id');
        expect((int) $coursesGenap[$ganjilCourse->id]->active_offerings_count)->toBe(0)
            ->and((int) $coursesGenap[$ganjilCourse->id]->offerings_count)->toBe(1)
            ->and((int) $coursesGenap[$genapCourse->id]->active_offerings_count)->toBe(1)
            ->and((int) $coursesGenap[$genapCourse->id]->offerings_count)->toBe(1);
    }

    public function test_lecturer_expertise_seeder_seeds_132_lecturers_covers_all_146_courses_and_respects_exclusions(): void
    {
        $this->seed([
            AcademicSeeder::class,
            GenapCourseCatalogSeeder::class,
            LecturerRosterSeeder::class,
        ]);

        $lecturer = Lecturer::query()->where('name', 'Alifya NFH, S.Pd., M.Pd.')->firstOrFail();
        $excludedCourse = Course::query()->where('code', '21B33C205')->firstOrFail();

        LecturerExpertise::query()->create([
            'lecturer_id' => $lecturer->id,
            'course_id' => $excludedCourse->id,
            'field' => LecturerExpertise::ADMIN_EXCLUDED,
        ]);

        $this->seed(LecturerExpertiseSeeder::class);

        expect(Lecturer::query()->count())->toBe(132)
            ->and(LecturerExpertise::query()->where('field', LecturerExpertise::ADMIN_TEACHING)->distinct('course_id')->count('course_id'))->toBe(146);

        // Pengecualian manual admin tidak ditimpa oleh seeder.
        $this->assertDatabaseMissing('lecturer_expertises', [
            'lecturer_id' => $lecturer->id,
            'course_id' => $excludedCourse->id,
            'field' => LecturerExpertise::ADMIN_TEACHING,
        ]);

        $countBefore = LecturerExpertise::query()->count();
        $this->seed(LecturerExpertiseSeeder::class);
        expect(LecturerExpertise::query()->count())->toBe($countBefore);
    }

    public function test_opening_new_semester_copies_lecturer_load_targets_and_rejects_duplicate_name(): void
    {
        $this->withoutVite();
        $admin = User::factory()->admin()->create();

        $oldPeriod = Period::factory()->create([
            'name' => 'Ganjil 2026/2027',
            'start_date' => '2026-09-01',
            'end_date' => '2027-01-15',
            'is_active' => true,
        ]);
        $lecturerA = Lecturer::factory()->create();
        $lecturerB = Lecturer::factory()->create();

        LecturerLoadTarget::create([
            'lecturer_id' => $lecturerA->id,
            'period_id' => $oldPeriod->id,
            'target_sks' => 12,
            'min_sks' => 6,
            'max_sks' => 16,
        ]);
        LecturerLoadTarget::create([
            'lecturer_id' => $lecturerB->id,
            'period_id' => $oldPeriod->id,
            'target_sks' => 8,
            'min_sks' => null,
            'max_sks' => 12,
        ]);

        // Nama duplikat (meski beda huruf besar/spasi) harus ditolak.
        $this->actingAs($admin)
            ->post(route('admin.academic.periods.store'), [
                'name' => '  ganjil   2026/2027  ',
                'start_date' => '2026-09-02',
                'end_date' => '2027-01-16',
            ])
            ->assertSessionHasErrors('name');

        // Membuka semester baru menyalin target SKS dari semester sebelumnya.
        $this->actingAs($admin)
            ->post(route('admin.academic.periods.store'), [
                'name' => 'Genap 2026/2027',
                'start_date' => '2027-02-01',
                'end_date' => '2027-06-20',
                'copy_time_slots' => '1',
                'copy_load_targets' => '1',
                'auto_generate_offerings' => '0',
                'activate_now' => '1',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.academic.index', ['tab' => 'semester']));

        $newPeriod = Period::query()->where('name', 'Genap 2026/2027')->firstOrFail();

        $this->assertDatabaseHas('lecturer_load_targets', [
            'period_id' => $newPeriod->id,
            'lecturer_id' => $lecturerA->id,
            'target_sks' => 12,
            'min_sks' => 6,
            'max_sks' => 16,
        ]);
        $this->assertDatabaseHas('lecturer_load_targets', [
            'period_id' => $newPeriod->id,
            'lecturer_id' => $lecturerB->id,
            'target_sks' => 8,
            'max_sks' => 12,
        ]);
    }

    public function test_parse_term_from_strings_handles_single_year_and_reversed_formats(): void
    {
        expect(Period::parseTermFromStrings('Genap 2026'))->toBe(['term' => 'genap', 'year' => 2025])
            ->and(Period::parseTermFromStrings('2026 Genap'))->toBe(['term' => 'genap', 'year' => 2025])
            ->and(Period::parseTermFromStrings('Ganjil 2026'))->toBe(['term' => 'ganjil', 'year' => 2026])
            ->and(Period::parseTermFromStrings('2025/2026 Genap'))->toBe(['term' => 'genap', 'year' => 2025])
            ->and(Period::parseTermFromStrings('Genap 2025/2026'))->toBe(['term' => 'genap', 'year' => 2025])
            ->and(Period::parseTermFromStrings('Ganjil 2026/2027'))->toBe(['term' => 'ganjil', 'year' => 2026]);

        $genapSingleYear = Period::factory()->make([
            'name' => 'Genap 2026',
            'start_date' => '2026-02-02',
            'end_date' => '2026-06-20',
        ]);

        expect($genapSingleYear->nextTermSuggestion()['name'])->toBe('Ganjil 2026/2027');
    }

    public function test_generate_from_curriculum_includes_non_numeric_curriculum_courses(): void
    {
        $period = Period::factory()->create([
            'name' => 'Ganjil 2026/2027',
            'start_date' => '2026-09-01',
            'end_date' => '2027-01-15',
            'is_active' => true,
        ]);

        $class = ClassGroup::factory()->create([
            'name' => 'PTIK A 2026',
            'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
            'cohort_year' => 2026,
            'is_active' => true,
        ]);

        $coursePrefixedYear = Course::factory()->create([
            'code' => 'K25-001',
            'name' => 'Pemrograman Berbasis Objek',
            'curriculum' => 'K2025',
            'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
            'semester' => 1,
            'track' => 'regular',
        ]);
        $courseTextOnly = Course::factory()->create([
            'code' => 'MBKM-001',
            'name' => 'Kewirausahaan Digital',
            'curriculum' => 'MBKM',
            'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
            'semester' => 1,
            'track' => 'regular',
        ]);

        $result = app(OfferingGeneratorService::class)->generateFromCurriculum($period);

        expect($result['created'])->toBe(2);

        $this->assertDatabaseHas('course_offerings', [
            'period_id' => $period->id,
            'course_id' => $coursePrefixedYear->id,
            'class_group_id' => $class->id,
        ]);
        $this->assertDatabaseHas('course_offerings', [
            'period_id' => $period->id,
            'course_id' => $courseTextOnly->id,
            'class_group_id' => $class->id,
        ]);
    }

    public function test_opening_inactive_period_with_auto_offerings_redirects_to_semester_tab(): void
    {
        $this->withoutVite();
        $admin = User::factory()->admin()->create();

        Period::factory()->create([
            'name' => 'Ganjil 2026/2027',
            'start_date' => '2026-09-01',
            'end_date' => '2027-01-15',
            'is_active' => true,
        ]);

        ClassGroup::factory()->create([
            'name' => 'PTIK A 2026',
            'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
            'cohort_year' => 2026,
            'is_active' => true,
        ]);
        Course::factory()->create([
            'code' => '25B09CKP03201',
            'name' => 'Struktur Data',
            'curriculum' => '2025',
            'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
            'semester' => 2,
            'track' => 'regular',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.academic.periods.store'), [
                'form' => 'period-new',
                'name' => 'Genap 2026/2027',
                'start_date' => '2027-02-01',
                'end_date' => '2027-06-20',
                'auto_generate_offerings' => '1',
                'activate_now' => '0',
            ])
            ->assertRedirect(route('admin.academic.index', ['tab' => 'semester']));

        $inactivePeriod = Period::query()->where('name', 'Genap 2026/2027')->firstOrFail();
        expect($inactivePeriod->is_active)->toBeFalse()
            ->and($inactivePeriod->courseOfferings()->count())->toBe(1);
    }
}
