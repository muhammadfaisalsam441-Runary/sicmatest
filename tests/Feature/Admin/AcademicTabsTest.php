<?php

use App\Models\Academic\CalendarException;
use App\Models\Academic\ClassGroup;
use App\Models\Academic\Course;
use App\Models\Academic\CourseOffering;
use App\Models\Academic\Period;
use App\Models\User\User;

/*
 * Regresi: partial tab-semester memakai Wita:: dan harus mengimpornya sendiri
 * (@use di halaman induk tidak berlaku di dalam @include).
 */
test('tab Semester & Kalender menampilkan hari libur tanpa galat', function () {
    $this->withoutVite();
    $period = Period::factory()->create(['is_active' => true]);
    CalendarException::factory()->create(['period_id' => $period->id, 'date' => '2026-12-25', 'note' => 'Hari Raya Natal']);

    $this->actingAs(User::factory()->admin()->create())
        ->get(route('admin.academic.index', ['tab' => 'semester']))
        ->assertOk()
        ->assertSee('Hari Raya Natal');
});

/*
 * Regresi: @class-open-form.window sempat terkompilasi sebagai direktif @class Blade menjadi class=""-open-form.window
 * sehingga tombol Tambah kelas dan Edit tidak membuka modal.
 */
test('tab Kelas merender listener modal dengan x-on yang valid dan mendukung tambah serta edit kelas', function () {
    $this->withoutVite();
    Period::factory()->create(['is_active' => true]);
    $admin = User::factory()->admin()->create();
    $existing = ClassGroup::factory()->create([
        'name' => 'PTIK A 2026',
        'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
        'cohort_year' => 2026,
        'student_count' => 35,
        'is_active' => true,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.academic.index', ['tab' => 'kelas']))
        ->assertOk()
        ->assertSee('x-on:class-open-form.window="openForm($event.detail)"', false)
        ->assertDontSee('class=""-open-form', false);

    $this->actingAs($admin)
        ->post(route('admin.academic.classes.store'), [
            'form' => 'class-new',
            'name' => 'PTIK ULANG 2026',
            'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
            'cohort_year' => 2026,
            'student_count' => 12,
        ])
        ->assertRedirect(route('admin.academic.index', ['tab' => 'kelas']));

    $this->assertDatabaseHas('class_groups', [
        'name' => 'PTIK ULANG 2026',
        'student_count' => 12,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.academic.classes.update', $existing), [
            'form' => 'class-edit',
            'class_group_id' => $existing->id,
            'name' => 'PTIK A 2026',
            'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
            'cohort_year' => 2026,
            'student_count' => 38,
            'is_active' => '1',
        ])
        ->assertRedirect(route('admin.academic.index', ['tab' => 'kelas']));

    expect($existing->fresh()->student_count)->toBe(38);
});

test('ketiga tabel Data Akademik menampilkan singkatan prodi PTIK/TEKOM, filter baru, dan kelas animasi hover', function () {
    $this->withoutVite();
    $admin = User::factory()->admin()->create();
    $period = Period::factory()->create(['name' => 'Ganjil 2026/2027', 'is_active' => true]);

    $ptikClass = ClassGroup::factory()->create([
        'name' => 'PTIK A 2026',
        'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
        'cohort_year' => 2026,
        'student_count' => 36,
        'is_active' => true,
    ]);
    $tekomClass = ClassGroup::factory()->create([
        'name' => 'TEKOM ES-A 2024',
        'study_program' => 'Teknik Komputer',
        'cohort_year' => 2024,
        'student_count' => 30,
        'is_active' => true,
    ]);

    $coursePtik = Course::factory()->create([
        'code' => '25B09CKP03114',
        'name' => 'Algoritma dan Pemrograman Dasar',
        'curriculum' => '2025',
        'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
        'semester' => 1,
        'track' => 'regular',
    ]);
    $courseTekom = Course::factory()->create([
        'code' => '21B01C503',
        'name' => 'Elektronika Lanjut',
        'curriculum' => '2021',
        'study_program' => 'Teknik Komputer',
        'semester' => 5,
        'track' => 'es',
    ]);

    CourseOffering::create([
        'period_id' => $period->id,
        'course_id' => $coursePtik->id,
        'class_group_id' => $ptikClass->id,
    ]);
    CourseOffering::create([
        'period_id' => $period->id,
        'course_id' => $courseTekom->id,
        'class_group_id' => $tekomClass->id,
    ]);

    expect(ClassGroup::shortProgram('Pendidikan Teknik Informatika dan Komputer'))->toBe('PTIK')
        ->and(ClassGroup::shortProgram('Teknik Komputer'))->toBe('TEKOM')
        ->and(ClassGroup::shortProgram(null))->toBe('Umum');

    $this->actingAs($admin)
        ->get(route('admin.academic.index', ['tab' => 'kelas']))
        ->assertOk()
        ->assertSee('sicma-academic-table', false)
        ->assertSee('sicma-table-row', false)
        ->assertSee('id="class-track-filter"', false)
        ->assertSee('>PTIK<', false)
        ->assertSee('>TEKOM<', false);

    $this->actingAs($admin)
        ->get(route('admin.academic.index', ['tab' => 'mata-kuliah']))
        ->assertOk()
        ->assertSee('sicma-academic-table', false)
        ->assertSee('sicma-table-row', false)
        ->assertSee('id="course-prodi-filter"', false)
        ->assertSee('id="course-track-filter"', false)
        ->assertSee('>PTIK<', false)
        ->assertSee('>TEKOM<', false);

    $this->actingAs($admin)
        ->get(route('admin.academic.index', ['tab' => 'penawaran']))
        ->assertOk()
        ->assertSee('sicma-academic-table', false)
        ->assertSee('sicma-table-row', false)
        ->assertSee('id="offering-semester-filter"', false)
        ->assertSee('id="offering-track-filter"', false)
        ->assertSee('>PTIK<', false)
        ->assertSee('>TEKOM<', false);
});
