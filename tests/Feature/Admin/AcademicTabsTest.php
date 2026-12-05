<?php

use App\Enums\CalendarExceptionType;
use App\Models\Academic\CalendarException;
use App\Models\Academic\ClassGroup;
use App\Models\Academic\Course;
use App\Models\Academic\CourseOffering;
use App\Models\Academic\Period;
use App\Models\Scheduling\ScheduleVersion;
use App\Models\User\User;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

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

test('semester tersimpan dan hari libur dapat diedit dan dihapus dengan aman', function () {
    $this->withoutVite();
    $admin = User::factory()->admin()->create();

    $active = Period::factory()->create([
        'name' => 'Ganjil 2026/2027',
        'start_date' => '2026-09-01',
        'end_date' => '2027-01-15',
        'is_active' => true,
    ]);

    $saved = Period::factory()->create([
        'name' => 'Genap 2026/2027',
        'start_date' => '2027-02-01',
        'end_date' => '2027-06-20',
        'is_active' => false,
    ]);

    $withSchedule = Period::factory()->create([
        'name' => 'Ganjil 2027/2028',
        'start_date' => '2027-09-01',
        'end_date' => '2028-01-15',
        'is_active' => false,
    ]);
    ScheduleVersion::factory()->create(['period_id' => $withSchedule->id]);

    $exception = CalendarException::factory()->create([
        'period_id' => $active->id,
        'date' => '2026-12-25',
        'type' => CalendarExceptionType::Holiday,
        'note' => 'Natal Lama',
    ]);

    // Halaman Semester & Kalender menampilkan kalender visual, tabel semester tersimpan, serta tombol ekspor/impor.
    $this->actingAs($admin)
        ->get(route('admin.academic.index', ['tab' => 'semester']))
        ->assertOk()
        ->assertSee('Kalender Akademik')
        ->assertSee('Semester Tersimpan')
        ->assertSee('Ekspor Excel')
        ->assertSee('Impor Excel')
        ->assertSee('Genap 2026/2027');

    // Edit semester tersimpan (non-aktif) tanpa mengubah status aktifnya.
    $this->actingAs($admin)
        ->put(route('admin.academic.periods.update', $saved), [
            'name' => 'Genap 2026/2027 Revisi',
            'start_date' => '2027-02-08',
            'end_date' => '2027-06-30',
            'uts_start' => '2027-04-05',
            'uts_end' => '2027-04-09',
            'uas_start' => '2027-06-21',
            'uas_end' => '2027-06-25',
        ])
        ->assertRedirect();

    $saved->refresh();
    expect($saved->name)->toBe('Genap 2026/2027 Revisi')
        ->and($saved->start_date->toDateString())->toBe('2027-02-08')
        ->and($saved->is_active)->toBeFalse();

    // Edit hari libur yang sudah tercatat.
    $this->actingAs($admin)
        ->put(route('admin.academic.exceptions.update', $exception), [
            'date' => '2026-12-26',
            'type' => 'no_class',
            'note' => 'Cuti Bersama Natal',
        ])
        ->assertRedirect();

    $exception->refresh();
    expect($exception->date->toDateString())->toBe('2026-12-26')
        ->and($exception->type)->toBe(CalendarExceptionType::NoClass)
        ->and($exception->note)->toBe('Cuti Bersama Natal');

    // Semester aktif dan semester yang punya jadwal tidak boleh dihapus.
    $this->actingAs($admin)
        ->delete(route('admin.academic.periods.destroy', $active))
        ->assertSessionHas('error');
    expect(Period::query()->whereKey($active->id)->exists())->toBeTrue();

    $this->actingAs($admin)
        ->delete(route('admin.academic.periods.destroy', $withSchedule))
        ->assertSessionHas('error');
    expect(Period::query()->whereKey($withSchedule->id)->exists())->toBeTrue();

    // Semester tersimpan yang belum berjadwal dapat dihapus.
    $this->actingAs($admin)
        ->delete(route('admin.academic.periods.destroy', $saved))
        ->assertRedirect(route('admin.academic.index', ['tab' => 'semester']));
    expect(Period::query()->whereKey($saved->id)->exists())->toBeFalse();
});

test('ekspor, unduh templat, dan impor kalender Excel (.xlsx) berfungsi akurat', function () {
    $this->withoutVite();
    $admin = User::factory()->admin()->create();

    $period = Period::factory()->create([
        'name' => 'Ganjil 2026/2027',
        'start_date' => '2026-09-01',
        'end_date' => '2027-01-15',
        'is_active' => true,
    ]);
    CalendarException::factory()->create([
        'period_id' => $period->id,
        'date' => '2026-12-25',
        'type' => CalendarExceptionType::Holiday,
        'note' => 'Hari Raya Natal',
    ]);

    // 1. Uji ekspor .xlsx
    $exportResponse = $this->actingAs($admin)
        ->get(route('admin.academic.calendar.export'))
        ->assertOk();

    $exportBytes = $exportResponse->streamedContent();
    $exportPath = tempnam(sys_get_temp_dir(), 'sicma_exp_').'.xlsx';
    file_put_contents($exportPath, $exportBytes);
    $exportedWorkbook = IOFactory::load($exportPath);
    @unlink($exportPath);

    expect($exportedWorkbook->getSheetNames())->toBe(['Kalender Semester', 'Hari Libur'])
        ->and($exportedWorkbook->getSheetByName('Kalender Semester')->getCell('A2')->getValue())->toBe('Ganjil 2026/2027')
        ->and($exportedWorkbook->getSheetByName('Hari Libur')->getCell('B2')->getValue())->toBe('2026-12-25')
        ->and($exportedWorkbook->getSheetByName('Hari Libur')->getCell('D2')->getValue())->toBe('Hari Raya Natal');

    // 2. Uji unduh templat .xlsx
    $templateResponse = $this->actingAs($admin)
        ->get(route('admin.academic.calendar.template'))
        ->assertOk();

    $templateBytes = $templateResponse->streamedContent();
    $templatePath = tempnam(sys_get_temp_dir(), 'sicma_tpl_').'.xlsx';
    file_put_contents($templatePath, $templateBytes);
    $templateWorkbook = IOFactory::load($templatePath);
    @unlink($templatePath);

    expect($templateWorkbook->getSheetNames())->toBe(['Kalender Semester', 'Hari Libur', 'Panduan']);

    // 3. Uji impor .xlsx (memperbarui semester baru + menambah rentang hari libur)
    $importBook = new Spreadsheet;
    $sheet1 = $importBook->getActiveSheet();
    $sheet1->setTitle('Kalender Semester');
    $sheet1->fromArray([
        ['Nama Semester', 'Mulai Kuliah', 'Akhir Kuliah', 'Mulai UTS', 'Selesai UTS', 'Mulai UAS', 'Selesai UAS'],
        ['Genap 2026/2027', '2027-02-01', '2027-06-25', '2027-04-05', '2027-04-09', '2027-06-14', '2027-06-18'],
    ]);

    $sheet2 = $importBook->createSheet();
    $sheet2->setTitle('Hari Libur');
    $sheet2->fromArray([
        ['Nama Semester', 'Tanggal', 'Sampai Tanggal (Opsional)', 'Jenis', 'Keterangan'],
        ['Genap 2026/2027', '2027-03-20', '2027-03-21', 'Tidak ada perkuliahan', 'Libur Awal Ramadan'],
    ]);

    $importPath = tempnam(sys_get_temp_dir(), 'sicma_imp_').'.xlsx';
    (new Xlsx($importBook))->save($importPath);

    $upload = new UploadedFile($importPath, 'kalender-impor.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

    $this->actingAs($admin)
        ->post(route('admin.academic.calendar.import'), [
            'file' => $upload,
        ])
        ->assertRedirect(route('admin.academic.index', ['tab' => 'semester']))
        ->assertSessionHas('toast');

    @unlink($importPath);

    $importedPeriod = Period::query()->where('name', 'Genap 2026/2027')->firstOrFail();
    expect($importedPeriod->start_date->toDateString())->toBe('2027-02-01')
        ->and($importedPeriod->uts_start->toDateString())->toBe('2027-04-05')
        ->and($importedPeriod->timeSlots()->count())->toBe(11)
        ->and($importedPeriod->calendarExceptions()->count())->toBe(2)
        ->and($importedPeriod->calendarExceptions()->orderBy('date')->first()->type)->toBe(CalendarExceptionType::NoClass)
        ->and($importedPeriod->calendarExceptions()->orderBy('date')->first()->note)->toBe('Libur Awal Ramadan');
});
