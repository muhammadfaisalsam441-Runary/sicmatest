<?php

use App\Enums\ImportRowStatus;
use App\Enums\ImportStatus;
use App\Enums\LecturerProfileStatus;
use App\Enums\ScheduleSource;
use App\Enums\ScheduleVersionStatus;
use App\Enums\SessionMode;
use App\Models\Academic\ClassGroup;
use App\Models\Academic\Course;
use App\Models\Academic\Period;
use App\Models\Lecturer\Lecturer;
use App\Models\Room\Room;
use App\Models\Scheduling\Import;
use App\Models\Scheduling\ScheduleSession;
use App\Models\User\User;
use App\Services\Scheduling\ScheduleImportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-11-04 10:00'));
    $this->period = Period::factory()->create();
    foreach ([['I', 450, 500], ['II', 500, 550], ['III', 550, 600], ['X', 940, 990]] as [$label, $start, $end]) {
        $this->period->timeSlots()->create(['label' => $label, 'start_minute' => $start, 'end_minute' => $end]);
    }
    ClassGroup::factory()->create(['name' => 'Tekom C', 'code' => 'TEKOM-C-2025']);
    ClassGroup::factory()->create(['name' => 'PTIK B', 'code' => 'PTIK-B-2025']);
    Course::factory()->create(['code' => 'TKM2301', 'name' => 'Pemrograman Web', 'sks' => 3]);
    Course::factory()->create(['code' => 'TKM2305', 'name' => 'Sistem Operasi', 'sks' => 2]);
    Room::factory()->create(['name' => 'AE 107']);
    Lecturer::factory()->create(['name' => 'Rina Kartika']);
    $this->admin = User::factory()->superAdmin()->create();
});

function scheduleCsv(array $rows): UploadedFile
{
    $handle = fopen('php://temp', 'r+');
    fputcsv($handle, ['Kelas', 'Kode MK', 'Mata Kuliah', 'Hari', 'Jam', 'Ruang', 'Dosen', 'Periode']);
    foreach ($rows as $row) {
        fputcsv($handle, $row);
    }
    rewind($handle);

    return UploadedFile::fake()->createWithContent('jadwal.csv', stream_get_contents($handle));
}

test('baris Hubungi Dosen disimpan sebagai sesi belum terjadwal, bukan jam 00.00', function () {
    $import = app(ScheduleImportService::class)->store(scheduleCsv([
        ['PTIK B', 'TKM2305', 'Sistem Operasi', '', 'Hubungi Dosen', '', 'Rina Kartika', ''],
    ]), $this->period, $this->admin);

    $draft = app(ScheduleImportService::class)->commit($import, $this->admin);
    $session = $draft->sessions()->sole();

    expect($session->mode)->toBe(SessionMode::Unscheduled)
        ->and($session->start_minute)->toBeNull()
        ->and($session->day_of_week)->toBeNull()
        ->and($session->source_raw['waktu'])->toBe('Hubungi Dosen');
});

test('jam yang berbeda dari slot ditandai tetapi nilai sumber dipertahankan', function () {
    $import = app(ScheduleImportService::class)->store(scheduleCsv([
        ['Tekom C', 'TKM2301', 'Pemrograman Web', 'Senin', '15.45-16.30', 'AE 107', 'Rina Kartika', ''],
    ]), $this->period, $this->admin);

    $row = $import->rows()->sole();

    expect($row->status)->toBe(ImportRowStatus::Warning)
        ->and(collect($row->issues)->pluck('message')->implode(' '))->toContain('15.45')->toContain('15.40')
        ->and($row->parsed['start_minute'])->toBe(945);
});

test('pengampu dan dua mitra menjadi beberapa pengajar, nama asing menjadi dosen perlu verifikasi', function () {
    $import = app(ScheduleImportService::class)->store(scheduleCsv([
        ['Tekom C', 'TKM2301', 'Pemrograman Web', 'Senin', '07.30-10.00', 'AE 107', 'Rina Kartika; Bpk. Arman; Ibu Nurul H.', 'sebelum UTS'],
    ]), $this->period, $this->admin);

    $row = $import->rows()->sole();
    $session = app(ScheduleImportService::class)->commit($import, $this->admin)->sessions()->with('lecturers')->sole();

    expect($row->status)->toBe(ImportRowStatus::Warning)
        ->and(collect($row->issues)->pluck('message')->implode(' '))->toContain('Terdeteksi lebih dari 1 dosen mitra')
        ->and($session->lecturers)->toHaveCount(3)
        ->and($session->lecturers->firstWhere('name', 'Rina Kartika')->pivot->role)->toBe('lead')
        ->and($session->lecturers->where('pivot.role', 'partner'))->toHaveCount(2)
        ->and($session->phase->value)->toBe('before_uts')
        ->and(Lecturer::query()->where('source_name', 'Bpk. Arman')->value('profile_status'))->toBe(LecturerProfileStatus::Unverified);
});

test('impor file yang sama dua kali tidak menggandakan data', function () {
    $content = scheduleCsv([['Tekom C', 'TKM2301', 'Pemrograman Web', 'Senin', '07.30-10.00', 'AE 107', 'Rina Kartika', '']]);
    $service = app(ScheduleImportService::class);

    $first = $service->store($content, $this->period, $this->admin);
    $second = $service->store($content, $this->period, $this->admin);

    $draft = $service->commit($first, $this->admin);
    $again = $service->commit($second, $this->admin);

    expect($second->id)->toBe($first->id)
        ->and($again->id)->toBe($draft->id)
        ->and(Import::query()->count())->toBe(1)
        ->and(ScheduleSession::query()->count())->toBe(1);
});

test('baris ganda dalam satu file dilewati dan baris bermasalah tidak masuk draf', function () {
    $import = app(ScheduleImportService::class)->store(scheduleCsv([
        ['Tekom C', 'TKM2301', 'Pemrograman Web', 'Senin', '07.30-10.00', 'AE 107', 'Rina Kartika', ''],
        ['Tekom C', 'TKM2301', 'Pemrograman Web', 'Senin', '07.30-10.00', 'AE 107', 'Rina Kartika', ''],
        ['Kelas Hantu', 'TKM2301', 'Pemrograman Web', 'Selasa', '07.30-10.00', 'AE 107', 'Rina Kartika', ''],
    ]), $this->period, $this->admin);

    expect($import->rows()->pluck('status')->map->value->all())->toBe(['ok', 'skipped', 'error'])
        ->and($import->summary['rows'])->toBe(3);

    $draft = app(ScheduleImportService::class)->commit($import, $this->admin);

    expect($draft->sessions()->count())->toBe(1)
        ->and($draft->status)->toBe(ScheduleVersionStatus::Draft)
        ->and($draft->source)->toBe(ScheduleSource::Import)
        ->and($import->fresh()->status)->toBe(ImportStatus::Committed);
});

test('ruang Online menjadi sesi online yang tidak memesan ruang', function () {
    $import = app(ScheduleImportService::class)->store(scheduleCsv([
        ['Tekom C', 'TKM2301', 'Pemrograman Web', 'Selasa', '07.30-10.00', 'Online', 'Rina Kartika', ''],
    ]), $this->period, $this->admin);

    $session = app(ScheduleImportService::class)->commit($import, $this->admin)->sessions()->sole();

    expect($session->mode)->toBe(SessionMode::Online)
        ->and($session->room_id)->toBeNull()
        ->and($session->blocksRoom())->toBeFalse();
});

test('alur impor lewat halaman admin sampai draf', function () {
    $this->withoutVite();

    $this->actingAs($this->admin)->get(route('admin.imports.create'))->assertOk()->assertSee('Impor jadwal perkuliahan');

    $response = $this->post(route('admin.imports.store'), [
        'period_id' => $this->period->id,
        'file' => scheduleCsv([['Tekom C', 'TKM2301', 'Pemrograman Web', 'Senin', '07.30-10.00', 'AE 107', 'Rina Kartika', '']]),
    ]);

    $import = Import::query()->sole();
    $response->assertRedirect(route('admin.imports.show', $import));

    $this->get(route('admin.imports.show', $import))->assertOk()->assertSee('Periksa hasil impor');
    $this->post(route('admin.imports.commit', $import))->assertRedirect(route('admin.drafts.show', $import->fresh()->schedule_version_id));

    $this->get(route('admin.schedules.template'))->assertDownload('templat-jadwal-sicma.xlsx');
    $this->get(route('admin.schedules.template', ['format' => 'csv']))->assertDownload('templat-jadwal-sicma.csv');
});

test('templat excel memuat format kolom lengkap dan dapat dibaca oleh parser impor', function () {
    $service = app(ScheduleImportService::class);
    $spreadsheet = $service->templateSpreadsheet();
    $tempFile = tempnam(sys_get_temp_dir(), 'tpl_test_');
    $writer = new Xlsx($spreadsheet);
    $writer->save($tempFile);

    $rows = $service->readRows($tempFile, 'xlsx');
    unlink($tempFile);

    expect($rows)->not->toBeEmpty()
        ->and($rows[0]['raw'])->toHaveKeys(['class', 'day', 'time', 'room', 'course_code', 'course_name', 'sks', 'lecturers', 'phase']);
});

test('file PDF ditolak dengan pesan yang jelas', function () {
    $this->actingAs($this->admin)
        ->post(route('admin.imports.store'), ['period_id' => $this->period->id, 'file' => UploadedFile::fake()->create('jadwal.pdf', 10, 'application/pdf')])
        ->assertSessionHasErrors(['file' => 'Format yang didukung: Excel (.xlsx, .xls) dan CSV. PDF belum dapat dibaca otomatis; simpan sebagai Excel dulu.']);
});

test('baris kelas berbeda di hari, jam, ruang, dan mata kuliah yang sama menjadi satu sesi gabungan', function () {
    $service = app(ScheduleImportService::class);
    $import = $service->store(scheduleCsv([
        ['Tekom C', 'TKM2301', 'Pemrograman Web', 'Senin', '07.30-10.00', 'AE 107', 'Rina Kartika', ''],
        ['PTIK B', 'TKM2301', 'Pemrograman Web', 'Senin', '07.30-10.00', 'AE 107', 'Rina Kartika', ''],
    ]), $this->period, $this->admin);

    $draft = $service->commit($import, $this->admin);
    $session = $draft->sessions()->sole();

    expect($session->participants()->pluck('name')->sort()->values()->all())->toBe(['PTIK B', 'Tekom C'])
        ->and($session->lecturers()->count())->toBe(1)
        ->and($draft->issues()->where('code', 'ROOM_CONFLICT')->exists())->toBeFalse()
        ->and($draft->issues()->where('code', 'LECTURER_CONFLICT')->exists())->toBeFalse();
});

test('file yang diunggah ulang diperiksa ulang jika status sebelumnya checked dan memiliki baris error', function () {
    $service = app(ScheduleImportService::class);

    // Upload file dengan kelas yang belum ada di database
    $fileContent = [['Kelas Baru Belum Ada', 'TKM2301', 'Pemrograman Web', 'Senin', '07.30-10.00', 'AE 107', 'Rina Kartika', '']];
    $file1 = scheduleCsv($fileContent);
    $import = $service->store($file1, $this->period, $this->admin);

    expect($import->status->value)->toBe('checked')
        ->and($import->summary['errors'])->toBe(1);

    // Sekarang tambahkan kelas baru ke master data
    ClassGroup::factory()->create(['name' => 'Kelas Baru Belum Ada', 'code' => 'KBB']);

    // Unggah ulang file dengan isi yang sama persis
    $file2 = scheduleCsv($fileContent);
    $rechecked = $service->store($file2, $this->period, $this->admin);

    expect($rechecked->id)->toBe($import->id)
        ->and($rechecked->summary['errors'])->toBe(0)
        ->and($rechecked->rows()->where('status', ImportRowStatus::Error)->count())->toBe(0);
});

test('baris luring beda durasi di ruang dan jam mulai yang sama digabung dan mengambil jam selesai terlama', function () {
    ClassGroup::factory()->create(['name' => 'PTIK U 21', 'code' => 'PTIK-U-21']);
    $service = app(ScheduleImportService::class);

    $import = $service->store(scheduleCsv([
        ['Tekom C', 'TKM2301', 'Pemrograman Web', 'Senin', '07.30-09.10', 'AE 107', 'Rina Kartika', ''],
        ['PTIK U 21', 'TKM2301', 'Pemrograman Web', 'Senin', '07.30-10.00', 'AE 107', 'Rina Kartika', ''],
    ]), $this->period, $this->admin);

    $rows = $import->rows()->orderBy('row_no')->get();
    $secondIssues = collect($rows[1]->issues);
    $draft = $service->commit($import, $this->admin);
    $session = $draft->sessions()->sole();

    expect($rows[1]->status)->toBe(ImportRowStatus::Ok)
        ->and($secondIssues->contains(fn (array $issue): bool => $issue['level'] === 'info' && str_contains($issue['message'], 'Digabung otomatis dengan baris #2')))->toBeTrue()
        ->and($session->start_minute)->toBe(450)
        ->and($session->end_minute)->toBe(600)
        ->and($session->participants()->pluck('name')->sort()->values()->all())->toBe(['PTIK U 21', 'Tekom C']);
});

test('baris daring dengan hari, jam mulai, mata kuliah, dan dosen pengampu yang sama digabung otomatis', function () {
    $service = app(ScheduleImportService::class);

    $import = $service->store(scheduleCsv([
        ['Tekom C', 'TKM2301', 'Pemrograman Web', 'Selasa', '07.30-10.00', 'Online', 'Rina Kartika', ''],
        ['PTIK B', 'TKM2301', 'Pemrograman Web', 'Selasa', '07.30-10.00', 'Online', 'Rina Kartika', ''],
    ]), $this->period, $this->admin);

    $rows = $import->rows()->orderBy('row_no')->get();
    $draft = $service->commit($import, $this->admin);
    $session = $draft->sessions()->sole();

    expect($rows[1]->status)->toBe(ImportRowStatus::Ok)
        ->and(collect($rows[1]->issues)->pluck('message')->implode(' '))->toContain('Digabung otomatis dengan baris #2')
        ->and($session->mode)->toBe(SessionMode::Online)
        ->and($session->participants()->pluck('name')->sort()->values()->all())->toBe(['PTIK B', 'Tekom C']);
});

test('baris dengan waktu, mata kuliah, dan pengampu sama tetapi ruang berbeda memunculkan peringatan near-joint', function () {
    Room::factory()->create(['name' => 'AE 105']);
    $service = app(ScheduleImportService::class);

    $import = $service->store(scheduleCsv([
        ['Tekom C', 'TKM2301', 'Pemrograman Web', 'Senin', '07.30-10.00', 'AE 107', 'Rina Kartika', ''],
        ['PTIK B', 'TKM2301', 'Pemrograman Web', 'Senin', '07.30-10.00', 'AE 105', 'Rina Kartika', ''],
    ]), $this->period, $this->admin);

    $rows = $import->rows()->orderBy('row_no')->get();
    $draft = $service->commit($import, $this->admin);

    expect($rows[1]->status)->toBe(ImportRowStatus::Warning)
        ->and(collect($rows[1]->issues)->pluck('message')->implode(' '))->toContain('Mirip baris #2')->toContain('ruang berbeda')
        ->and($draft->sessions()->count())->toBe(2);
});

test('impor baris Sebelum UTS dan Setelah UTS pada jam dan ruang sama tidak dianggap duplikat', function () {
    Lecturer::factory()->create(['name' => 'Budi Santoso']);
    $service = app(ScheduleImportService::class);

    $import = $service->store(scheduleCsv([
        ['Tekom C', 'TKM2301', 'Pemrograman Web', 'Senin', '07.30-10.00', 'AE 107', 'Rina Kartika', 'Sebelum UTS'],
        ['Tekom C', 'TKM2301', 'Pemrograman Web', 'Senin', '07.30-10.00', 'AE 107', 'Budi Santoso', 'Setelah UTS'],
    ]), $this->period, $this->admin);

    expect($import->summary['rows'])->toBe(2)
        ->and($import->summary['skipped'])->toBe(0)
        ->and($import->rows()->where('status', ImportRowStatus::Skipped)->count())->toBe(0);

    $draft = $service->commit($import, $this->admin);

    expect($draft->sessions()->count())->toBe(2)
        ->and($draft->sessions()->pluck('phase')->map->value->sort()->values()->all())->toBe(['after_uts', 'before_uts']);
});

test('impor tanpa kolom opsional Mata Kuliah atau Ruang tidak crash 500 dan tidak mengunci hash', function () {
    $csv = "Kelas,Kode MK,Hari,Jam,Dosen\nTekom C,TKM2301,Senin,07.30-10.00,Rina Kartika\n";
    $file = UploadedFile::fake()->createWithContent('minimal.csv', $csv);

    $import = app(ScheduleImportService::class)->store($file, $this->period, $this->admin);

    expect($import->status)->toBe(ImportStatus::Checked)
        ->and($import->summary['rows'])->toBe(1)
        ->and($import->summary['errors'])->toBe(0);
});

test('impor file baru tidak menampilkan toast duplikat sedangkan unggah ulang menampilkannya', function () {
    $this->withoutVite();
    $file1 = scheduleCsv([['Tekom C', 'TKM2301', 'Pemrograman Web', 'Senin', '07.30-10.00', 'AE 107', 'Rina Kartika', '']]);
    $file2 = scheduleCsv([['Tekom C', 'TKM2301', 'Pemrograman Web', 'Senin', '07.30-10.00', 'AE 107', 'Rina Kartika', '']]);

    $this->actingAs($this->admin)
        ->post(route('admin.imports.store'), ['period_id' => $this->period->id, 'file' => $file1])
        ->assertRedirect()
        ->assertSessionMissing('toast');

    $this->actingAs($this->admin)
        ->post(route('admin.imports.store'), ['period_id' => $this->period->id, 'file' => $file2])
        ->assertRedirect()
        ->assertSessionHas('toast', fn (array $toast): bool => ($toast['title'] ?? null) === 'File sudah pernah diimpor');
});

test('unggah ulang file yang sebelumnya hanya Warning memeriksa ulang setelah data master ruang dilengkapi', function () {
    $service = app(ScheduleImportService::class);
    $content = [['Tekom C', 'TKM2301', 'Pemrograman Web', 'Senin', '07.30-10.00', 'Lab Baru 99', 'Rina Kartika', '']];

    $first = $service->store(scheduleCsv($content), $this->period, $this->admin);
    expect($first->summary['warnings'])->toBe(1)
        ->and($first->rows()->sole()->parsed['room_id'])->toBeNull();

    $room = Room::factory()->create(['name' => 'Lab Baru 99']);

    $rechecked = $service->store(scheduleCsv($content), $this->period, $this->admin);
    expect($rechecked->id)->toBe($first->id)
        ->and($rechecked->summary['warnings'])->toBe(0)
        ->and($rechecked->rows()->sole()->parsed['room_id'])->toBe($room->id);
});

test('parser impor menolak jam di luar 00-23 atau menit di luar 00-59 sebagai error dan filter online mengecualikan baris error', function () {
    $this->withoutVite();
    $service = app(ScheduleImportService::class);

    $import = $service->store(scheduleCsv([
        ['Tekom C', 'TKM2301', 'Pemrograman Web', 'Senin', '24.00-25.00', 'AE 107', 'Rina Kartika', ''],
        ['Kelas Hantu', 'TKM2301', 'Pemrograman Web', 'Selasa', '07.30-10.00', 'Online', 'Rina Kartika', ''],
        ['PTIK B', 'TKM2305', 'Sistem Operasi', 'Selasa', '07.30-10.00', 'Online', 'Rina Kartika', ''],
    ]), $this->period, $this->admin);

    $rows = $import->rows()->orderBy('row_no')->get();
    expect($rows[0]->status)->toBe(ImportRowStatus::Error)
        ->and($import->summary['online'])->toBe(1);

    $response = $this->actingAs($this->admin)
        ->get(route('admin.imports.show', [$import, 'filter' => 'online']))
        ->assertOk();

    expect($response->viewData('rows')->total())->toBe(1);
});

test('halaman impor berstatus Failed menampilkan alert bahaya beserta pesan galat', function () {
    $this->withoutVite();
    $failedImport = Import::create([
        'period_id' => $this->period->id,
        'original_name' => 'rusak.xlsx',
        'file_path' => 'imports/rusak.xlsx',
        'file_hash' => hash('sha256', 'rusak'),
        'status' => ImportStatus::Failed,
        'summary' => ['error' => 'Header templat tidak ditemukan.'],
        'created_by' => $this->admin->id,
    ]);

    $this->actingAs($this->admin)
        ->get(route('admin.imports.show', $failedImport))
        ->assertOk()
        ->assertSee('Impor file gagal diproses')
        ->assertSee('Header templat tidak ditemukan.')
        ->assertDontSee('Hasil baca belum otomatis siap ditetapkan');
});
