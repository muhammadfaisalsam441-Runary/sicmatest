<?php

use App\Enums\CalendarExceptionType;
use App\Models\Academic\CalendarException;
use App\Models\Academic\ClassGroup;
use App\Models\Academic\Course;
use App\Models\Academic\CourseOffering;
use App\Models\Academic\Period;
use App\Models\Scheduling\ScheduleSession;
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

test('impor kalender tanpa semester aktif dan berkas korup mengembalikan pesan galat ramah tanpa 500', function () {
    $this->withoutVite();
    $admin = User::factory()->admin()->create();

    // 1. Berkas .xlsx korup (struktur ZIP valid agar lolos MIME, namun XML workbook rusak) saat belum ada semester aktif.
    $validBook = new Spreadsheet;
    $validBook->getActiveSheet()->setCellValue('A1', 'Nama Semester');
    $corruptPath = tempnam(sys_get_temp_dir(), 'sicma_corrupt_').'.xlsx';
    (new Xlsx($validBook))->save($corruptPath);
    $zip = new ZipArchive;
    if ($zip->open($corruptPath) === true) {
        $zip->addFromString('xl/workbook.xml', '<<<BROKEN XML NOT VALID>>>');
        $zip->close();
    }
    $corruptUpload = new UploadedFile($corruptPath, 'rusak.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

    $this->actingAs($admin)
        ->from(route('admin.academic.index', ['tab' => 'semester']))
        ->post(route('admin.academic.calendar.import'), [
            'form' => 'calendar-import',
            'file' => $corruptUpload,
        ])
        ->assertRedirect(route('admin.academic.index', ['tab' => 'semester']))
        ->assertSessionHas('error', 'Berkas tidak dapat dibaca. Pastikan format Excel/CSV valid dan tidak rusak.');

    @unlink($corruptPath);

    // 2. Berkas valid tapi hanya berisi sheet hari libur tanpa ada semester aktif di database.
    $holidayOnlyBook = new Spreadsheet;
    $sheet = $holidayOnlyBook->getActiveSheet();
    $sheet->setTitle('Hari Libur');
    $sheet->fromArray([
        ['Nama Semester', 'Tanggal', 'Jenis', 'Keterangan'],
        ['Semester Tidak Ada', '2026-12-25', 'Hari libur', 'Natal'],
    ]);
    $holidayOnlyPath = tempnam(sys_get_temp_dir(), 'sicma_empty_').'.xlsx';
    (new Xlsx($holidayOnlyBook))->save($holidayOnlyPath);
    $holidayUpload = new UploadedFile($holidayOnlyPath, 'libur-saja.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

    $this->actingAs($admin)
        ->from(route('admin.academic.index', ['tab' => 'semester']))
        ->post(route('admin.academic.calendar.import'), [
            'form' => 'calendar-import',
            'file' => $holidayUpload,
        ])
        ->assertRedirect(route('admin.academic.index', ['tab' => 'semester']))
        ->assertSessionHas('error');

    @unlink($holidayOnlyPath);
});

test('ClassGroup::formatCode membatasi panjang maksimal 40 karakter termasuk saat tabrakan dan edit massal', function () {
    $this->withoutVite();
    $admin = User::factory()->admin()->create();
    $longName = 'Pendidikan Teknik Informatika Konsentrasi Rekayasa Perangkat'; // 60 karakter

    $firstCode = ClassGroup::formatCode($longName, 2026);
    expect(strlen($firstCode))->toBeLessThanOrEqual(40);

    $created = ClassGroup::factory()->create([
        'name' => $longName,
        'code' => $firstCode,
        'study_program' => 'PTIK',
        'cohort_year' => 2026,
        'is_active' => true,
    ]);

    $collisionCode = ClassGroup::formatCode($longName, 2026);
    expect(strlen($collisionCode))->toBeLessThanOrEqual(40)
        ->and($collisionCode)->not->toBe($firstCode);

    // Tambah kelas nama 60 karakter lewat form tidak gagal validasi kolom code yang tersembunyi.
    $this->actingAs($admin)
        ->post(route('admin.academic.classes.store'), [
            'form' => 'class-new',
            'name' => $longName,
            'study_program' => 'PTIK',
            'cohort_year' => 2026,
            'student_count' => 35,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('admin.academic.index', ['tab' => 'kelas']));

    $stored = ClassGroup::query()->where('id', '!=', $created->id)->where('name', $longName)->firstOrFail();
    expect(strlen($stored->code))->toBeLessThanOrEqual(40)
        ->and($stored->study_program)->toBe('Pendidikan Teknik Informatika dan Komputer');

    // Edit massal dengan key array tidak berurutan (misal sebagian baris tersembunyi oleh filter) tetap sukses.
    $this->actingAs($admin)
        ->put(route('admin.academic.classes.bulk-update'), [
            'form' => 'bulk_classes',
            'classes' => [
                3 => [
                    'id' => $created->id,
                    'name' => $longName,
                    'study_program' => 'TEKOM',
                    'cohort_year' => 2027,
                    'student_count' => 42,
                    'is_active' => '1',
                ],
            ],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('admin.academic.index', ['tab' => 'kelas']));

    $created->refresh();
    expect(strlen($created->code))->toBeLessThanOrEqual(40)
        ->and($created->study_program)->toBe('Teknik Komputer')
        ->and($created->student_count)->toBe(42);
});

test('counter pill tab Kelas hanya menghitung kelas aktif dan mendeduplikasi filter prodi', function () {
    $this->withoutVite();
    $admin = User::factory()->admin()->create();

    ClassGroup::factory()->create([
        'name' => 'PTIK A 2026',
        'study_program' => 'PTIK',
        'cohort_year' => 2026,
        'student_count' => 35,
        'is_active' => true,
    ]);
    ClassGroup::factory()->create([
        'name' => 'PTIK B 2026',
        'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
        'cohort_year' => 2026,
        'student_count' => null,
        'is_active' => true,
    ]);
    ClassGroup::factory()->create([
        'name' => 'PTIK A 2020',
        'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
        'cohort_year' => 2020,
        'student_count' => 40,
        'is_active' => false,
    ]);
    ClassGroup::factory()->create([
        'name' => 'PTIK B 2020',
        'study_program' => 'PTIK',
        'cohort_year' => 2020,
        'student_count' => null,
        'is_active' => false,
    ]);

    $response = $this->actingAs($admin)
        ->get(route('admin.academic.index', ['tab' => 'kelas']))
        ->assertOk()
        ->assertSee('Semua (4)')
        ->assertSee('Perlu Dilengkapi (1)')
        ->assertSee('Lengkap (1)')
        ->assertSee('Arsip (2)');

    expect($response->viewData('classStats'))->toBe([
        'total' => 4,
        'needs_attention' => 1,
        'complete' => 1,
        'inactive' => 2,
    ])->and($response->viewData('distinctPrograms')->all())->toBe(['PTIK']);
});

test('hapus massal penawaran melindungi penawaran terjadwal dan tetap menghapus yang belum terjadwal', function () {
    $this->withoutVite();
    $admin = User::factory()->admin()->create();
    $period = Period::factory()->create(['is_active' => true]);
    $version = ScheduleVersion::factory()->create(['period_id' => $period->id]);

    $class = ClassGroup::factory()->create([
        'name' => 'PTIK A 2026',
        'study_program' => 'Pendidikan Teknik Informatika dan Komputer',
        'cohort_year' => 2026,
        'is_active' => true,
    ]);
    $courseScheduled = Course::factory()->create(['code' => 'MK-JADWAL']);
    $courseFree = Course::factory()->create(['code' => 'MK-BEBAS']);

    $scheduledOffering = CourseOffering::create([
        'period_id' => $period->id,
        'course_id' => $courseScheduled->id,
        'class_group_id' => $class->id,
    ]);
    $freeOffering = CourseOffering::create([
        'period_id' => $period->id,
        'course_id' => $courseFree->id,
        'class_group_id' => $class->id,
    ]);

    ScheduleSession::factory()->create([
        'schedule_version_id' => $version->id,
        'course_offering_id' => $scheduledOffering->id,
    ]);

    // Render tab penawaran: checkbox untuk baris terjadwal harus disabled.
    $this->actingAs($admin)
        ->get(route('admin.academic.index', ['tab' => 'penawaran']))
        ->assertOk()
        ->assertSee('Sudah terjadwal di draf dan dilindungi dari penghapusan massal');

    // Submit campuran: yang bebas terhapus, yang terjadwal tetap terlindungi.
    $this->actingAs($admin)
        ->post(route('admin.academic.offerings.batch-delete'), [
            'form' => 'offering-batch-delete',
            'offering_ids' => [$scheduledOffering->id, $freeOffering->id],
        ])
        ->assertRedirect(route('admin.academic.index', ['tab' => 'penawaran']))
        ->assertSessionHas('toast', fn (array $toast): bool => $toast['type'] === 'success'
            && str_contains($toast['title'], '1 penawaran')
            && str_contains((string) ($toast['message'] ?? ''), '1 penawaran'));

    expect(CourseOffering::query()->whereKey($freeOffering->id)->exists())->toBeFalse()
        ->and(CourseOffering::query()->whereKey($scheduledOffering->id)->exists())->toBeTrue();

    // Submit khusus yang terjadwal saja -> mengembalikan error.
    $this->actingAs($admin)
        ->from(route('admin.academic.index', ['tab' => 'penawaran']))
        ->post(route('admin.academic.offerings.batch-delete'), [
            'form' => 'offering-batch-delete',
            'offering_ids' => [$scheduledOffering->id],
        ])
        ->assertRedirect(route('admin.academic.index', ['tab' => 'penawaran']))
        ->assertSessionHas('error');
});

test('edit mata kuliah menormalisasi study_program dan pembuatan ulang kode MK terhapus memulihkan data', function () {
    $this->withoutVite();
    $admin = User::factory()->admin()->create();

    $ptikCourse = Course::factory()->create([
        'code' => 'MK-PTIK-01',
        'name' => 'Pemrograman Web',
        'sks' => 3,
        'study_program' => 'PTIK',
        'semester' => 3,
        'track' => 'regular',
    ]);
    $customCourse = Course::factory()->create([
        'code' => 'MK-KUSTOM-01',
        'name' => 'Pengantar Robotika',
        'sks' => 2,
        'study_program' => 'Pendidikan Teknologi Informasi',
        'semester' => 2,
        'track' => 'regular',
    ]);

    $this->actingAs($admin)
        ->get(route('admin.academic.index', ['tab' => 'mata-kuliah']))
        ->assertOk()
        ->assertSee('Pendidikan Teknologi Informasi');

    // Update MK dengan study_program 'PTIK' dinormalisasi dan tidak hilang menjadi null.
    $this->actingAs($admin)
        ->put(route('admin.academic.courses.update', $ptikCourse), [
            'form' => 'course-edit',
            'course_id' => $ptikCourse->id,
            'code' => 'MK-PTIK-01',
            'name' => 'Pemrograman Web Lanjut',
            'sks' => 3,
            'study_program' => 'PTIK',
            'semester' => 3,
            'track' => 'regular',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('admin.academic.index', ['tab' => 'mata-kuliah']));

    expect($ptikCourse->fresh()->study_program)->toBe('Pendidikan Teknik Informatika dan Komputer');

    // Hapus MK lalu buat ulang dengan kode yang sama -> otomatis dipulihkan tanpa terjebak unique soft-delete.
    $this->actingAs($admin)
        ->delete(route('admin.academic.courses.destroy', $customCourse))
        ->assertRedirect();
    expect(Course::query()->whereKey($customCourse->id)->exists())->toBeFalse();

    $this->actingAs($admin)
        ->post(route('admin.academic.courses.store'), [
            'form' => 'course-new',
            'code' => 'MK-KUSTOM-01',
            'name' => 'Pengantar Robotika Baru',
            'sks' => 3,
            'study_program' => 'TEKOM',
            'semester' => 4,
            'track' => 'regular',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('admin.academic.index', ['tab' => 'mata-kuliah']));

    $restored = Course::query()->where('code', 'MK-KUSTOM-01')->firstOrFail();
    expect($restored->id)->toBe($customCourse->id)
        ->and($restored->name)->toBe('Pengantar Robotika Baru')
        ->and($restored->study_program)->toBe('Teknik Komputer');
});

test('validasi semester menolak UTS/UAS parsial, mengizinkan nama 80 karakter, dan membatasi rentang hari libur 90 hari', function () {
    $this->withoutVite();
    $admin = User::factory()->admin()->create();
    $period = Period::factory()->create([
        'name' => 'Ganjil 2026/2027',
        'start_date' => '2026-09-01',
        'end_date' => '2027-01-15',
        'is_active' => true,
    ]);

    // UTS parsial (hanya uts_start tanpa uts_end) ditolak.
    $this->actingAs($admin)
        ->put(route('admin.academic.periods.update', $period), [
            'form' => 'period-edit',
            'name' => str_repeat('A', 75),
            'start_date' => '2026-09-01',
            'end_date' => '2027-01-15',
            'uts_start' => '2026-10-20',
            'uts_end' => '',
        ])
        ->assertSessionHasErrors('uts_end');

    // Nama 75 karakter (<= 80) dengan UTS lengkap diterima.
    $this->actingAs($admin)
        ->put(route('admin.academic.periods.update', $period), [
            'form' => 'period-edit',
            'name' => str_repeat('A', 75),
            'start_date' => '2026-09-01',
            'end_date' => '2027-01-15',
            'uts_start' => '2026-10-20',
            'uts_end' => '2026-10-24',
        ])
        ->assertSessionHasNoErrors();

    expect($period->fresh()->name)->toBe(str_repeat('A', 75));

    // Rentang hari libur > 90 hari ditolak.
    $this->actingAs($admin)
        ->post(route('admin.academic.exceptions.store', $period), [
            'form' => 'exception-add',
            'date' => '2026-09-10',
            'until' => '2027-02-01',
            'type' => 'holiday',
            'note' => 'Rentang terlalu panjang',
        ])
        ->assertSessionHasErrors('until');
});

test('tab Penawaran tetap merender tanpa 500 meski ClassGroup pada penawaran di-soft-delete', function () {
    $this->withoutVite();
    $admin = User::factory()->admin()->create();
    $period = Period::factory()->create(['is_active' => true]);
    $class = ClassGroup::factory()->create(['name' => 'PTIK Arsip Terhapus 2022']);
    $course = Course::factory()->create(['code' => 'MK-SOFTDEL', 'name' => 'Sistem Operasi']);

    CourseOffering::create([
        'period_id' => $period->id,
        'course_id' => $course->id,
        'class_group_id' => $class->id,
    ]);
    $class->delete();

    $this->actingAs($admin)
        ->get(route('admin.academic.index', ['tab' => 'penawaran']))
        ->assertOk()
        ->assertSee('PTIK Arsip Terhapus 2022')
        ->assertSee('Sistem Operasi');
});

test('view-transition hanya aktif selama transisi agar modal dan tabel layar penuh tidak tertutup header atas', function () {
    $css = file_get_contents(resource_path('css/app.css'));
    $js = file_get_contents(resource_path('js/navigation.js'));
    $tableScroll = file_get_contents(resource_path('views/components/table-scroll.blade.php'));

    expect($css)
        ->toContain('html.sicma-vt-active #main-content')
        ->not->toContain("\n#main-content {\n    view-transition-name: main-content;\n}")
        ->and($js)
        ->toContain("classList.add('sicma-vt-active')")
        ->toContain("classList.remove('sicma-vt-active')")
        ->toContain('[data-table-fullscreen="true"]')
        ->and($tableScroll)
        ->toContain('z-[45]')
        ->toContain('z-50 flex flex-col');
});
