<?php

use App\Enums\ReservationStatus;
use App\Enums\ScheduleVersionStatus;
use App\Enums\SessionPhase;
use App\Enums\TeachingRole;
use App\Models\Academic\ClassGroup;
use App\Models\Academic\Course;
use App\Models\Academic\CourseOffering;
use App\Models\Academic\Period;
use App\Models\Lecturer\Lecturer;
use App\Models\Lecturer\TeachingAssignment;
use App\Models\Reservation\Reservation;
use App\Models\Room\Room;
use App\Models\Scheduling\ScheduleVersion;
use App\Models\User\AuditLog;
use App\Models\User\User;
use App\Services\Academic\LecturerService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    $this->withoutVite();
    $this->travelTo(CarbonImmutable::parse('2026-11-04 10:00'));
});

test('komponen x-toast otomatis memancarkan toast galat untuk default bag dan named error bag', function (): void {
    $defaultView = $this->withViewErrors(['email' => ['Format email belum valid.']])
        ->blade('<x-toast />');

    $defaultView
        ->assertSee('Periksa kembali isian', false)
        ->assertSee('Format email belum valid.', false);

    $namedView = $this->withViewErrors([
        'rooms.1.capacity' => ['Kapasitas minimal 1 orang.'],
        'rooms.2.name' => ['Nama ruang wajib diisi.'],
    ], 'bulk_rooms')->blade('<x-toast />');

    $namedView
        ->assertSee('Periksa kembali isian', false)
        ->assertSee('Kapasitas minimal 1 orang. (+1 kesalahan lainnya)', false);
});

test('layout auth merender fallback-error, data-login-url, data-validation-errors, alert halaman auth, dan toast EnsureKetiApproved', function (): void {
    $loginErrorResponse = $this->withSession(['error' => 'Sesi masuk bermasalah.'])
        ->get(route('login'))
        ->assertOk();

    expect($loginErrorResponse->getContent())
        ->toContain('data-login-url="'.route('login').'"')
        ->toContain('data-validation-errors="false"')
        ->toContain('Tindakan belum berhasil')
        ->toContain('Sesi masuk bermasalah.');

    $this->flushSession();

    $loginValidationResponse = $this->followingRedirects()
        ->from(route('login'))
        ->post(route('login.store'), [])
        ->assertOk();

    expect($loginValidationResponse->getContent())
        ->toContain('data-validation-errors="true"')
        ->toContain('Periksa kembali isian');

    $unverifiedKeti = User::factory()->unverified()->pendingKeti()->create();
    $this->actingAs($unverifiedKeti)
        ->withSession(['error' => 'Email tidak dapat diubah saat ini.'])
        ->get(route('verification.email.edit'))
        ->assertOk()
        ->assertSee('Email tidak dapat diubah saat ini.');

    $pendingKeti = User::factory()->pendingKeti()->create();
    $this->actingAs($pendingKeti)
        ->withSession(['error' => 'Pengajuan belum dapat diperbarui.'])
        ->get(route('keti.application'))
        ->assertOk()
        ->assertSee('Pengajuan belum dapat diperbarui.');

    $this->actingAs($pendingKeti)
        ->get(route('keti.search'))
        ->assertRedirect(route('keti.application'))
        ->assertSessionHas('toast', [
            'type' => 'warning',
            'title' => 'Akses dibatasi',
            'message' => 'Akun Keti belum disetujui atau belum terhubung ke kelas aktif.',
        ]);

    auth()->logout();

    $resetUrl = route('password.reset', ['token' => 'token-palsu', 'email' => 'keti@example.test']);
    $this->followingRedirects()
        ->from($resetUrl)
        ->post(route('password.update'), [
            'token' => '',
            'email' => 'keti@example.test',
            'password' => 'SandiBaru123!',
            'password_confirmation' => 'SandiBaru123!',
        ])
        ->assertOk()
        ->assertSee('token');
});

test('layout public merender fallback-error ketika session error tersedia', function (): void {
    $response = $this->withSession(['error' => 'Gagal memuat informasi ruang publik.'])
        ->get(route('public.guide'))
        ->assertOk();

    expect($response->getContent())
        ->toContain('data-toast-host')
        ->toContain('Tindakan belum berhasil')
        ->toContain('Gagal memuat informasi ruang publik.');
});

test('PostTooLargeException merender halaman 413 berbahasa Indonesia untuk HTML dan pesan 413 JSON untuk permintaan JSON', function (): void {
    Route::post('/_test/post-too-large', static function (): never {
        throw new PostTooLargeException;
    });

    $htmlResponse = $this->post('/_test/post-too-large')
        ->assertStatus(413);

    expect($htmlResponse->getContent())
        ->toContain('Kode 413')
        ->toContain('Ukuran Berkas Terlalu Besar');

    $this->postJson('/_test/post-too-large')
        ->assertStatus(413)
        ->assertExactJson([
            'message' => 'Ukuran berkas atau data yang dikirim terlalu besar. Perkecil berkas lalu coba lagi.',
        ]);
});

test('impor dosen menolak berkas xls korup dan header Nama hilang tanpa 500 serta memberi toast warning bila 0 baris berubah', function (): void {
    $admin = User::factory()->admin()->create();
    $lecturerService = app(LecturerService::class);

    $corruptXls = UploadedFile::fake()->createWithContent('corrupt.xls', 'bukan-berkas-excel-valid');
    expectDomainCode(fn () => $lecturerService->import($corruptXls), 'LECTURER_IMPORT_INVALID');

    $this->actingAs($admin)
        ->from(route('admin.lecturers.index'))
        ->post(route('admin.lecturers.import'), ['file' => $corruptXls])
        ->assertRedirect(route('admin.lecturers.index'))
        ->assertSessionHas('error_code', 'LECTURER_IMPORT_INVALID')
        ->assertSessionHas('error');

    $missingHeaderCsv = UploadedFile::fake()->createWithContent('tanpa-nama.csv', "NIP,Homebase\n199001012020011001,JTIK\n");
    expectDomainCode(fn () => $lecturerService->import($missingHeaderCsv), 'LECTURER_IMPORT_HEADER_MISSING');

    $this->actingAs($admin)
        ->from(route('admin.lecturers.index'))
        ->post(route('admin.lecturers.import'), ['file' => $missingHeaderCsv])
        ->assertRedirect(route('admin.lecturers.index'))
        ->assertSessionHas('error_code', 'LECTURER_IMPORT_HEADER_MISSING')
        ->assertSessionHas('error');

    $emptyRowsCsv = UploadedFile::fake()->createWithContent('kosong.csv', "Nama,NIP\n,\n");

    $this->actingAs($admin)
        ->from(route('admin.lecturers.index'))
        ->post(route('admin.lecturers.import'), ['file' => $emptyRowsCsv])
        ->assertRedirect(route('admin.lecturers.index'))
        ->assertSessionHas('toast', [
            'type' => 'warning',
            'title' => 'Tidak ada data dosen yang ditambahkan atau diperbarui.',
        ]);
});

test('penugasan mengajar massal memancarkan toast warning ketika 0 kelas berhasil ditugaskan karena pengampu terkunci', function (): void {
    $admin = User::factory()->admin()->create();
    $period = Period::factory()->create();
    $course = Course::factory()->create();
    $offering = CourseOffering::factory()->for($period)->for($course)->create();
    $lockedLecturer = Lecturer::factory()->create();
    $otherLecturer = Lecturer::factory()->create();

    TeachingAssignment::factory()
        ->for($offering, 'courseOffering')
        ->for($lockedLecturer)
        ->create([
            'role' => TeachingRole::Lead,
            'phase' => SessionPhase::Full,
            'is_locked' => true,
        ]);

    $this->actingAs($admin)
        ->from(route('admin.teaching.index'))
        ->post(route('admin.teaching.batch'), [
            'offering_ids' => [$offering->id],
            'lecturer_id' => $otherLecturer->id,
            'role' => TeachingRole::Lead->value,
            'phase' => SessionPhase::Full->value,
        ])
        ->assertRedirect(route('admin.teaching.index'))
        ->assertSessionHas('toast');

    $toast = session('toast');
    expect($toast['type'])->toBe('warning')
        ->and($toast['title'])->toBe('Tidak ada kelas yang diperbarui');
});

test('keti reschedule menampilkan banner error dan toast pada DomainException', function (): void {
    $classGroup = ClassGroup::factory()->create(['name' => 'Tekom A']);
    $keti = User::factory()->approvedKeti($classGroup)->create();
    $lead = Lecturer::factory()->create(['name' => 'Dosen Bentrok']);
    $roomA = Room::factory()->create(['name' => 'AE 101']);
    $roomB = Room::factory()->create(['name' => 'AE 102']);

    $session = meetingSession([$classGroup], [
        'title' => 'Algoritma',
        'day_of_week' => 1,
        'start_minute' => 480,
        'end_minute' => 630,
        'room_id' => $roomA->id,
    ], [
        [$lead, TeachingRole::Lead, SessionPhase::Full],
    ]);

    // Blokir ruang B di slot tujuan agar pemindahan melempar DomainException.
    scheduleBlock($roomB, '2026-11-10 10:00', '2026-11-10 12:30');

    $response = $this->actingAs($keti)
        ->post(route('keti.meetings.reschedule.store'), [
            'session_id' => $session->id,
            'original_date' => '2026-11-09',
            'start_at' => '2026-11-10 10:00',
            'room_id' => $roomB->id,
            'lecturer_ids' => [$lead->id],
            'idempotency_key' => (string) str()->uuid(),
        ])
        ->assertRedirect()
        ->assertSessionHas('reschedule_error')
        ->assertSessionHas('toast');

    expect(session('toast.type'))->toBe('error')
        ->and(session('toast.title'))->toBe('Pemindahan jadwal belum berhasil');

    $redirectUrl = $response->headers->get('Location');
    $this->get($redirectUrl)
        ->assertOk()
        ->assertSee('Slot ini belum bisa dipakai')
        ->assertSee('Pemindahan jadwal belum berhasil');
});

test('keti my-class merender error photo dan lecturer_ids di dalam modal yang relevan', function (): void {
    $classGroup = ClassGroup::factory()->create(['name' => 'Tekom B']);
    $keti = User::factory()->approvedKeti($classGroup)->create();
    $lead = Lecturer::factory()->create(['name' => 'Dosen Pengampu']);
    $room = Room::factory()->create(['name' => 'AE 201']);

    // Rabu 2026-11-04 pukul 10:00 (menit 600): ongoing (check-in aktif) dan upcoming (jadikan online aktif).
    $ongoingSession = meetingSession([$classGroup], [
        'title' => 'Jaringan Komputer',
        'day_of_week' => 3,
        'start_minute' => 570,
        'end_minute' => 720,
        'room_id' => $room->id,
    ], [
        [$lead, TeachingRole::Lead, SessionPhase::Full],
    ]);

    $upcomingSession = meetingSession([$classGroup], [
        'title' => 'Sistem Operasi',
        'day_of_week' => 3,
        'start_minute' => 780,
        'end_minute' => 900,
        'room_id' => $room->id,
    ], [
        [$lead, TeachingRole::Lead, SessionPhase::Full],
    ]);

    $myClassUrl = route('keti.my-class', ['tanggal' => '2026-11-04']);

    $photoResponse = $this->actingAs($keti)
        ->followingRedirects()
        ->from($myClassUrl)
        ->post(route('keti.my-class.checkin'), [
            'session_id' => $ongoingSession->id,
            'original_date' => '2026-11-04',
        ])
        ->assertOk()
        ->assertSee('Check-in foto belum berhasil');

    expect($photoResponse->getContent())->toContain('checkin-session-'.$ongoingSession->id);

    $onlineResponse = $this->actingAs($keti)
        ->followingRedirects()
        ->from($myClassUrl)
        ->post(route('keti.meetings.online.store'), [
            'session_id' => $upcomingSession->id,
            'original_date' => '2026-11-04',
            'idempotency_key' => (string) str()->uuid(),
            'lecturer_ids' => [],
        ])
        ->assertOk()
        ->assertSee('Periksa kembali isian');

    expect($onlineResponse->getContent())->toContain('online-'.$upcomingSession->id);
});

test('keti reservations show memisahkan banner lapor-kendala dari Check-in foto belum berhasil', function (): void {
    officialVersion();
    $classGroup = ClassGroup::factory()->create(['name' => 'Tekom D']);
    $keti = User::factory()->approvedKeti($classGroup)->create();
    $room = Room::factory()->create(['name' => 'AE 301']);

    $inUseReservation = Reservation::factory()
        ->for($room)
        ->for($classGroup)
        ->for($keti, 'creator')
        ->create([
            'status' => ReservationStatus::InUse,
            'start_at' => CarbonImmutable::parse('2026-11-04 09:30'),
            'end_at' => CarbonImmutable::parse('2026-11-04 11:30'),
            'actual_start_at' => CarbonImmutable::parse('2026-11-04 09:35'),
        ]);

    $inUseUrl = route('keti.reservations.show', $inUseReservation);
    $this->actingAs($keti)
        ->followingRedirects()
        ->from($inUseUrl)
        ->post(route('keti.reservations.report', $inUseReservation), [
            'form_context' => 'report',
            'issue' => config('sicma.facility_issues')[0],
            'note' => str_repeat('a', 301),
        ])
        ->assertOk()
        ->assertSee('Laporan kendala belum terkirim')
        ->assertDontSee('Check-in foto belum berhasil');

    $bookedReservation = Reservation::factory()
        ->for($room)
        ->for($classGroup)
        ->for($keti, 'creator')
        ->create([
            'status' => ReservationStatus::Booked,
            'start_at' => CarbonImmutable::parse('2026-11-04 10:00'),
            'end_at' => CarbonImmutable::parse('2026-11-04 11:30'),
        ]);

    $bookedUrl = route('keti.reservations.show', $bookedReservation);
    $this->actingAs($keti)
        ->followingRedirects()
        ->from($bookedUrl)
        ->post(route('keti.reservations.start', $bookedReservation), [])
        ->assertOk()
        ->assertSee('Check-in foto belum berhasil')
        ->assertDontSee('Laporan kendala belum terkirim');
});

test('admin establishment merender error lock_version dan tab-rules aman tanpa semester aktif', function (): void {
    $superAdmin = User::factory()->superAdmin()->create();
    $period = Period::factory()->create();
    $draft = ScheduleVersion::factory()->for($period)->create([
        'status' => ScheduleVersionStatus::Ready,
        'lock_version' => 2,
    ]);

    AuditLog::query()->create([
        'user_id' => $superAdmin->id,
        'action' => 'schedule.checked',
        'auditable_type' => $draft->getMorphClass(),
        'auditable_id' => $draft->id,
        'after' => ['lock_version' => $draft->lock_version],
    ]);

    $establishmentUrl = route('admin.schedules.index', ['tab' => 'penetapan', 'draf' => $draft->id]);

    $this->actingAs($superAdmin)
        ->followingRedirects()
        ->from($establishmentUrl)
        ->post(route('admin.drafts.publish', $draft), [
            'effective_from' => '2026-11-10',
        ])
        ->assertOk()
        ->assertSee('Penetapan jadwal belum berhasil')
        ->assertSee('Lock version wajib diisi.');

    Period::query()->update(['is_active' => false]);

    $this->actingAs($superAdmin)
        ->get(route('admin.academic.index', ['tab' => 'aturan']))
        ->assertOk()
        ->assertSee('Belum Ada Semester Aktif');
});
