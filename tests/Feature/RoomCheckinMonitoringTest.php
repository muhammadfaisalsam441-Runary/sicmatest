<?php

use App\Enums\CheckinVerificationStatus;
use App\Enums\ReservationStatus;
use App\Enums\RoomBlockSource;
use App\Enums\SessionPhase;
use App\Enums\TeachingRole;
use App\Models\Academic\ClassGroup;
use App\Models\Lecturer\Lecturer;
use App\Models\Reservation\Reservation;
use App\Models\Room\Room;
use App\Models\Room\RoomBlock;
use App\Models\Room\RoomCheckin;
use App\Models\Scheduling\ScheduleSession;
use App\Models\User\AppNotification;
use App\Models\User\AuditLog;
use App\Models\User\User;
use App\Services\Academic\MeetingRescheduleService;
use App\Services\Room\ReservationService;
use App\Services\Room\RoomCheckinService;
use App\Services\Room\RoomClosureService;
use App\Services\Scheduling\ScheduleBlockBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo(CarbonImmutable::parse('2026-11-04 10:00'));
    officialVersion();
    Storage::fake('local');

    $this->classGroup = ClassGroup::factory()->create(['name' => 'Tekom C']);
    $this->keti = User::factory()->approvedKeti($this->classGroup)->create(['name' => 'Dimas Pratama']);
    $this->admin = User::factory()->admin()->create(['name' => 'Admin JTIK']);
});

test('reservasi wajib unggah foto saat mulai gunakan dan menampilkan bukti check-in pada detail reservasi', function () {
    $room = Room::factory()->create(['name' => 'AE 107']);
    $reservation = app(ReservationService::class)->create(
        $this->keti,
        $room,
        now(),
        now()->addHour(),
        'Diskusi proyek akhir',
        20,
        (string) str()->uuid(),
    );

    $this->actingAs($this->keti)
        ->from(route('keti.reservations.show', $reservation))
        ->post(route('keti.reservations.start', $reservation), ['note' => 'Tanpa foto'])
        ->assertRedirect(route('keti.reservations.show', $reservation))
        ->assertSessionHasErrors('photo');

    expect($reservation->fresh()->status)->toBe(ReservationStatus::Booked)
        ->and(RoomCheckin::query()->count())->toBe(0);

    $photo = UploadedFile::fake()->image('ruangan.jpg', 800, 600);

    $this->actingAs($this->keti)
        ->post(route('keti.reservations.start', $reservation), [
            'photo' => $photo,
            'note' => 'Ruangan siap digunakan',
        ])
        ->assertRedirect(route('keti.reservations.show', $reservation))
        ->assertSessionHasNoErrors();

    $checkin = RoomCheckin::query()->where('reservation_id', $reservation->id)->sole();

    expect($reservation->fresh()->status)->toBe(ReservationStatus::InUse)
        ->and($checkin->source_type)->toBe('reservation')
        ->and($checkin->room_id)->toBe($room->id)
        ->and($checkin->class_group_id)->toBe($this->classGroup->id)
        ->and($checkin->submitted_by)->toBe($this->keti->id)
        ->and($checkin->location_status)->toBe('not_collected')
        ->and($checkin->verification_status)->toBe(CheckinVerificationStatus::Submitted)
        ->and($checkin->note)->toBe('Ruangan siap digunakan');

    Storage::disk('local')->assertExists($checkin->photo_path);

    $this->actingAs($this->keti)
        ->get(route('keti.reservations.show', $reservation))
        ->assertOk()
        ->assertSee('Bukti foto check-in')
        ->assertSee('Menunggu tinjauan')
        ->assertSee('Dimas Pratama')
        ->assertSee('Lihat Foto');
});

test('Keti kelas dapat check-in foto kuliah terjadwal di My Class dalam jendela H-15 hingga selesai', function () {
    $room = Room::factory()->create(['name' => 'AE 101']);
    $lecturer = Lecturer::factory()->create(['name' => 'Dr. Andi']);
    $session = meetingSession(
        [$this->classGroup],
        [
            'title' => 'Algoritma Lanjut',
            'day_of_week' => 3,
            'start_minute' => 600,
            'end_minute' => 700,
            'room_id' => $room->id,
        ],
        [[$lecturer, TeachingRole::Lead, SessionPhase::Full]],
    );

    $this->travelTo(CarbonImmutable::parse('2026-11-04 09:50'));

    $this->actingAs($this->keti)
        ->from(route('keti.my-class', ['tanggal' => '2026-11-04']))
        ->post(route('keti.my-class.checkin'), [
            'session_id' => $session->id,
            'original_date' => '2026-11-04',
            'photo' => UploadedFile::fake()->image('kelas.jpg', 1024, 768),
            'note' => 'Kelas dimulai tepat waktu',
        ])
        ->assertRedirect(route('keti.my-class', ['tanggal' => '2026-11-04']))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('toast.title', 'Check-in foto tersimpan');

    $checkin = RoomCheckin::query()
        ->where('source_type', 'schedule')
        ->where('schedule_session_id', $session->id)
        ->sole();

    expect($checkin->occurrence_date->toDateString())->toBe('2026-11-04')
        ->and($checkin->room_id)->toBe($room->id)
        ->and($checkin->class_group_id)->toBe($this->classGroup->id)
        ->and($checkin->submitted_by)->toBe($this->keti->id)
        ->and($checkin->verification_status)->toBe(CheckinVerificationStatus::Submitted)
        ->and($checkin->location_status)->toBe('not_collected');

    Storage::disk('local')->assertExists($checkin->photo_path);

    $this->actingAs($this->keti)
        ->get(route('keti.my-class', ['tanggal' => '2026-11-04']))
        ->assertOk()
        ->assertSee('Menunggu tinjauan')
        ->assertSee('Lihat Foto');
});

test('check-in foto kuliah terjadwal ditolak di luar jendela waktu dan untuk Keti kelas lain', function () {
    $room = Room::factory()->create(['name' => 'AE 102']);
    $session = meetingSession(
        [$this->classGroup],
        [
            'title' => 'Basis Data',
            'day_of_week' => 3,
            'start_minute' => 660,
            'end_minute' => 760,
            'room_id' => $room->id,
        ],
    );

    // 10:00 adalah 60 menit sebelum 11:00 -> di luar jendela H-15.
    $this->actingAs($this->keti)
        ->from(route('keti.my-class', ['tanggal' => '2026-11-04']))
        ->post(route('keti.my-class.checkin'), [
            'session_id' => $session->id,
            'original_date' => '2026-11-04',
            'photo' => UploadedFile::fake()->image('terlalu-awal.jpg', 800, 600),
        ])
        ->assertRedirect(route('keti.my-class', ['tanggal' => '2026-11-04']))
        ->assertSessionHas('error_code', 'CHECKIN_WINDOW_CLOSED');

    expect(RoomCheckin::query()->count())->toBe(0);

    // Dalam jendela waktu, namun diajukan oleh Keti dari kelas lain.
    $this->travelTo(CarbonImmutable::parse('2026-11-04 10:50'));
    $otherKeti = User::factory()->approvedKeti(ClassGroup::factory()->create(['name' => 'PTIK A']))->create();
    $photo = UploadedFile::fake()->image('kelas-lain.jpg', 800, 600);

    expectDomainCode(
        fn () => app(RoomCheckinService::class)->recordForScheduleSession($session, CarbonImmutable::parse('2026-11-04'), $otherKeti, $photo),
        'NOT_CLASS_REPRESENTATIVE',
    );

    $this->actingAs($otherKeti)
        ->from(route('keti.my-class', ['tanggal' => '2026-11-04']))
        ->post(route('keti.my-class.checkin'), [
            'session_id' => $session->id,
            'original_date' => '2026-11-04',
            'photo' => UploadedFile::fake()->image('kelas-lain-http.jpg', 800, 600),
        ])
        ->assertRedirect(route('keti.my-class', ['tanggal' => '2026-11-04']))
        ->assertSessionHas('error_code', 'NOT_CLASS_REPRESENTATIVE');

    expect(RoomCheckin::query()->count())->toBe(0);
});

test('endpoint foto check-in privat menegakkan otorisasi Keti kelas, Admin, dan tamu', function () {
    $room = Room::factory()->create(['name' => 'AE 103']);
    $reservation = app(ReservationService::class)->create(
        $this->keti,
        $room,
        now(),
        now()->addHour(),
        'Latihan presentasi',
        15,
        (string) str()->uuid(),
    );

    $checkin = app(RoomCheckinService::class)->recordForReservation(
        $reservation,
        $this->keti,
        UploadedFile::fake()->image('bukti.jpg', 800, 600),
    );

    $sameClassKeti = User::factory()->approvedKeti($this->classGroup)->create();
    $otherClassKeti = User::factory()->approvedKeti(ClassGroup::factory()->create(['name' => 'Tekom D']))->create();

    // Tamu diarahkan ke login pada rute Keti maupun Admin.
    $this->get(route('keti.checkins.photo', $checkin))->assertRedirect(route('login'));
    $this->get(route('admin.monitoring.photo', $checkin))->assertRedirect(route('login'));

    // Keti pemilik / sekelas diizinkan, Keti kelas lain ditolak 403.
    $this->actingAs($this->keti)
        ->get(route('keti.checkins.photo', $checkin))
        ->assertOk()
        ->assertHeader('Cache-Control', 'max-age=3600, private')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    $this->actingAs($sameClassKeti)
        ->get(route('keti.checkins.photo', $checkin))
        ->assertOk();

    $this->actingAs($otherClassKeti)
        ->get(route('keti.checkins.photo', $checkin))
        ->assertForbidden();

    // Admin diizinkan pada endpoint monitoring, Keti ditolak 403.
    $this->actingAs($this->admin)
        ->get(route('admin.monitoring.photo', $checkin))
        ->assertOk()
        ->assertHeader('Cache-Control', 'max-age=3600, private')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    $this->actingAs($this->keti)
        ->get(route('admin.monitoring.photo', $checkin))
        ->assertForbidden();
});

test('monitoring ruang admin menampilkan kuliah terjadwal dan reservasi, KPI akurat, serta filter jenis, ruang, dan status', function () {
    $roomSchedule = Room::factory()->create(['name' => 'AE 101']);
    $roomOverdue = Room::factory()->create(['name' => 'AE 102']);
    $roomFlagged = Room::factory()->create(['name' => 'AE 103']);

    $otherClass = ClassGroup::factory()->create(['name' => 'PTIK B']);
    $otherKeti = User::factory()->approvedKeti($otherClass)->create(['name' => 'Rani Wijaya']);

    // 1. Kuliah terjadwal mulai 09:00 (pukul 10:00 sudah lewat >15 menit tanpa check-in -> overdue_checkin)
    meetingSession(
        [$this->classGroup],
        [
            'title' => 'Sistem Operasi',
            'day_of_week' => 3,
            'start_minute' => 540,
            'end_minute' => 660,
            'room_id' => $roomOverdue->id,
        ],
    );

    // 2. Kuliah terjadwal mulai 09:50 dan sudah check-in (submitted -> pending_review / perlu tinjau)
    $checkedSession = meetingSession(
        [$otherClass],
        [
            'title' => 'Jaringan Komputer',
            'day_of_week' => 3,
            'start_minute' => 590,
            'end_minute' => 700,
            'room_id' => $roomSchedule->id,
        ],
    );
    app(RoomCheckinService::class)->recordForScheduleSession(
        $checkedSession,
        CarbonImmutable::parse('2026-11-04'),
        $otherKeti,
        UploadedFile::fake()->image('jarkom.jpg', 800, 600),
    );

    // 3. Reservasi aktif mulai 10:00 oleh kelas lain dengan bukti check-in ditandai bermasalah (flagged)
    $thirdClass = ClassGroup::factory()->create(['name' => 'Tekom D']);
    $thirdKeti = User::factory()->approvedKeti($thirdClass)->create(['name' => 'Budi Santoso']);
    $flaggedReservation = app(ReservationService::class)->create(
        $thirdKeti,
        $roomFlagged,
        now(),
        now()->addHour(),
        'Rapat Proyek',
        12,
        (string) str()->uuid(),
    );
    $flaggedCheckin = app(RoomCheckinService::class)->recordForReservation(
        $flaggedReservation,
        $thirdKeti,
        UploadedFile::fake()->image('rapat.jpg', 800, 600),
    );
    app(RoomCheckinService::class)->review(
        $flaggedCheckin,
        $this->admin,
        CheckinVerificationStatus::Flagged,
        'Ruangan terlihat kosong',
    );

    $response = $this->actingAs($this->admin)
        ->get(route('admin.monitoring.index', ['tanggal' => '2026-11-04']))
        ->assertOk()
        ->assertDontSee('>Terapkan<', false)
        ->assertSee('@change="$el.form.requestSubmit()"', false)
        ->assertViewHas('summary', [
            'active_now' => 3,
            'verified' => 0,
            'pending_review' => 1,
            'overdue_checkin' => 1,
            'flagged' => 1,
            'needs_review' => 2,
            'released' => 0,
            'total' => 3,
        ])
        ->assertSee('Sistem Operasi')
        ->assertSee('Jaringan Komputer')
        ->assertSee('Rapat Proyek');

    expect($response->viewData('items'))->toHaveCount(3);

    // Filter jenis=reservation
    $this->actingAs($this->admin)
        ->get(route('admin.monitoring.index', ['tanggal' => '2026-11-04', 'jenis' => 'reservation']))
        ->assertOk()
        ->assertSee('Rapat Proyek')
        ->assertDontSee('Sistem Operasi')
        ->assertDontSee('Jaringan Komputer');

    // Filter ruang=$roomSchedule->id
    $this->actingAs($this->admin)
        ->get(route('admin.monitoring.index', ['tanggal' => '2026-11-04', 'ruang' => $roomSchedule->id]))
        ->assertOk()
        ->assertSee('Jaringan Komputer')
        ->assertDontSee('Sistem Operasi')
        ->assertDontSee('Rapat Proyek');

    // Filter status=overdue_checkin
    $overdueResponse = $this->actingAs($this->admin)
        ->get(route('admin.monitoring.index', ['tanggal' => '2026-11-04', 'status' => 'overdue_checkin']))
        ->assertOk()
        ->assertSee('Sistem Operasi')
        ->assertDontSee('Jaringan Komputer')
        ->assertDontSee('Rapat Proyek');

    expect($overdueResponse->viewData('items'))->toHaveCount(1)
        ->and($overdueResponse->viewData('items')->first()['checkin_status'])->toBe('overdue_checkin');
});

test('admin dapat memverifikasi dan menandai bukti check-in serta membebaskan blok jadwal hari ini saja', function () {
    $roomReservation = Room::factory()->create(['name' => 'AE 201']);
    $reservation = app(ReservationService::class)->create(
        $this->keti,
        $roomReservation,
        now(),
        now()->addHour(),
        'Simulasi Ujian',
        25,
        (string) str()->uuid(),
    );
    $checkin = app(RoomCheckinService::class)->recordForReservation(
        $reservation,
        $this->keti,
        UploadedFile::fake()->image('simulasi.jpg', 800, 600),
    );

    // Verifikasi Submitted -> Verified
    $this->actingAs($this->admin)
        ->from(route('admin.monitoring.index'))
        ->post(route('admin.monitoring.review', $checkin), [
            'status' => CheckinVerificationStatus::Verified->value,
        ])
        ->assertRedirect(route('admin.monitoring.index'))
        ->assertSessionHasNoErrors();

    expect($checkin->fresh()->verification_status)->toBe(CheckinVerificationStatus::Verified)
        ->and($checkin->fresh()->reviewed_by)->toBe($this->admin->id)
        ->and($checkin->fresh()->reviewed_at)->not->toBeNull();

    // Flagged pada check-in baru: wajib review_note
    $this->actingAs($this->admin)
        ->from(route('admin.monitoring.index'))
        ->post(route('admin.monitoring.review', $checkin), [
            'status' => CheckinVerificationStatus::Flagged->value,
            'review_note' => '',
        ])
        ->assertRedirect(route('admin.monitoring.index'))
        ->assertSessionHasErrors('review_note');

    $this->actingAs($this->admin)
        ->from(route('admin.monitoring.index'))
        ->post(route('admin.monitoring.review', $checkin), [
            'status' => CheckinVerificationStatus::Flagged->value,
            'review_note' => 'Foto buram dan bukan ruang AE 201',
        ])
        ->assertRedirect(route('admin.monitoring.index'))
        ->assertSessionHasNoErrors();

    expect($checkin->fresh()->verification_status)->toBe(CheckinVerificationStatus::Flagged)
        ->and($checkin->fresh()->review_note)->toBe('Foto buram dan bukan ruang AE 201')
        ->and(AppNotification::query()
            ->where('user_id', $this->keti->id)
            ->where('type', 'checkin.flagged')
            ->exists())->toBeTrue();

    // Pembebasan blok jadwal hari ini: hanya nonaktifkan blok hari ini, ScheduleSession dan blok pekan depan tetap utuh.
    $roomSchedule = Room::factory()->create(['name' => 'AE 202']);
    $session = meetingSession(
        [$this->classGroup],
        [
            'title' => 'Rekayasa Perangkat Lunak',
            'day_of_week' => 3,
            'start_minute' => 600,
            'end_minute' => 720,
            'room_id' => $roomSchedule->id,
        ],
    );

    $todayBlock = RoomBlock::query()
        ->where('source_type', RoomBlockSource::Schedule)
        ->where('source_id', $session->id)
        ->whereDate('start_at', '2026-11-04')
        ->sole();

    $nextWeekBlock = RoomBlock::query()
        ->where('source_type', RoomBlockSource::Schedule)
        ->where('source_id', $session->id)
        ->whereDate('start_at', '2026-11-11')
        ->sole();

    $this->actingAs($this->admin)
        ->from(route('admin.monitoring.index'))
        ->post(route('admin.monitoring.release', $todayBlock), [
            'reason' => 'Kelas ditiadakan sesuai info prodi',
        ])
        ->assertRedirect(route('admin.monitoring.index'))
        ->assertSessionHasNoErrors();

    expect($todayBlock->fresh()->is_active)->toBeFalse()
        ->and($todayBlock->fresh()->released_at)->not->toBeNull()
        ->and($todayBlock->fresh()->released_by)->toBe($this->admin->id)
        ->and($todayBlock->fresh()->release_reason)->toBe('Kelas ditiadakan sesuai info prodi')
        ->and($nextWeekBlock->fresh()->is_active)->toBeTrue()
        ->and($nextWeekBlock->fresh()->released_at)->toBeNull()
        ->and(ScheduleSession::query()->whereKey($session->id)->exists())->toBeTrue()
        ->and(AuditLog::query()->where('action', 'room_block.released_by_admin')->exists())->toBeTrue()
        ->and(AppNotification::query()
            ->where('user_id', $this->keti->id)
            ->where('type', 'room_block.released_by_admin')
            ->exists())->toBeTrue();
});

test('perintah sicma:prune-checkin-photos menghapus file foto kedaluwarsa sambil menjaga file baru dan metadata database', function () {
    config(['sicma.checkin.retention_days' => 60]);
    $this->travelBack();

    $disk = Storage::disk('local');
    $expiredPath = 'checkins/2026/08/expired-photo.jpg';
    $recentPath = 'checkins/2026/11/recent-photo.jpg';

    $disk->put($expiredPath, 'expired-bytes');
    $disk->put($recentPath, 'recent-bytes');

    touch($disk->path($expiredPath), now()->subDays(61)->getTimestamp());
    touch($disk->path($recentPath), now()->subDays(10)->getTimestamp());

    $expiredCheckin = RoomCheckin::factory()->create([
        'submitted_by' => $this->keti->id,
        'class_group_id' => $this->classGroup->id,
        'photo_path' => $expiredPath,
        'checked_in_at' => now()->subDays(61),
    ]);

    $recentCheckin = RoomCheckin::factory()->create([
        'submitted_by' => $this->keti->id,
        'class_group_id' => $this->classGroup->id,
        'photo_path' => $recentPath,
        'checked_in_at' => now()->subDays(10),
    ]);

    $this->artisan('sicma:prune-checkin-photos')
        ->assertSuccessful();

    $disk->assertMissing($expiredPath);
    $disk->assertExists($recentPath);

    expect(RoomCheckin::query()->whereKey($expiredCheckin->id)->exists())->toBeTrue()
        ->and(RoomCheckin::query()->whereKey($recentCheckin->id)->exists())->toBeTrue()
        ->and($expiredCheckin->fresh()->photo_path)->toBe($expiredPath);

    $this->actingAs($this->admin)
        ->get(route('admin.monitoring.photo', $expiredCheckin))
        ->assertNotFound();

    $this->actingAs($this->keti)
        ->get(route('keti.checkins.photo', $expiredCheckin))
        ->assertNotFound();
});

test('endpoint admin monitoring menegakkan otorisasi, validasi tanggal, dan filter status needs_review', function () {
    $checkin = RoomCheckin::factory()->create([
        'submitted_by' => $this->keti->id,
        'class_group_id' => $this->classGroup->id,
    ]);
    $block = scheduleBlock(Room::factory()->create(['name' => 'AE 301']), '2026-11-04 13:00', '2026-11-04 14:40');

    // Tamu diarahkan ke login
    $this->get(route('admin.monitoring.index'))->assertRedirect(route('login'));
    $this->post(route('admin.monitoring.review', $checkin), ['status' => 'verified'])->assertRedirect(route('login'));
    $this->post(route('admin.monitoring.release', $block), ['reason' => 'Kosong'])->assertRedirect(route('login'));

    // Keti dan admin nonaktif ditolak 403
    $inactiveAdmin = User::factory()->admin()->create(['is_active' => false]);

    foreach ([$this->keti, $inactiveAdmin] as $actor) {
        $this->actingAs($actor)->get(route('admin.monitoring.index'))->assertForbidden();
        $this->actingAs($actor)->post(route('admin.monitoring.review', $checkin), ['status' => 'verified'])->assertForbidden();
        $this->actingAs($actor)->post(route('admin.monitoring.release', $block), ['reason' => 'Kosong'])->assertForbidden();
    }

    // Tanggal rollover (2026-02-31) jatuh kembali ke hari ini, status tak dikenal diabaikan
    $this->actingAs($this->admin)
        ->get(route('admin.monitoring.index', ['tanggal' => '2026-02-31', 'status' => 'tidak-valid']))
        ->assertOk()
        ->assertViewHas('date', fn (CarbonImmutable $d): bool => $d->toDateString() === '2026-11-04')
        ->assertViewHas('statusFilter', null);

    // Payload review tidak valid
    $this->actingAs($this->admin)
        ->from(route('admin.monitoring.index'))
        ->post(route('admin.monitoring.review', $checkin), ['status' => 'submitted'])
        ->assertRedirect(route('admin.monitoring.index'))
        ->assertSessionHasErrors('status');
});

test('keti dapat kirim ulang foto reservasi yang ditandai lewat HTTP dan check-in terjadwal terverifikasi tidak dapat ditimpa', function () {
    $room = Room::factory()->create(['name' => 'AE 302']);
    $reservation = app(ReservationService::class)->create(
        $this->keti,
        $room,
        now(),
        now()->addHour(),
        'Praktikum Jaringan',
        20,
        (string) str()->uuid(),
    );

    $this->actingAs($this->keti)
        ->post(route('keti.reservations.start', $reservation), [
            'photo' => UploadedFile::fake()->image('awal.jpg', 800, 600),
            'note' => 'Foto awal',
        ])
        ->assertRedirect(route('keti.reservations.show', $reservation));

    $checkin = RoomCheckin::query()->where('reservation_id', $reservation->id)->sole();
    $oldPath = $checkin->photo_path;

    // Belum ditandai -> kirim ulang ditolak
    $this->actingAs($this->keti)
        ->from(route('keti.reservations.show', $reservation))
        ->post(route('keti.reservations.checkin', $reservation), [
            'photo' => UploadedFile::fake()->image('tolak.jpg', 800, 600),
        ])
        ->assertRedirect(route('keti.reservations.show', $reservation))
        ->assertSessionHas('error_code', 'INVALID_STATUS_TRANSITION');

    // Admin menandai bermasalah (dua kali dengan catatan identik hanya kirim 1 notifikasi)
    app(RoomCheckinService::class)->review($checkin, $this->admin, CheckinVerificationStatus::Flagged, 'Foto kurang jelas');
    app(RoomCheckinService::class)->review($checkin->fresh(), $this->admin, CheckinVerificationStatus::Flagged, 'Foto kurang jelas');

    expect(AppNotification::query()->where('user_id', $this->keti->id)->where('type', 'checkin.flagged')->count())->toBe(1);

    // Keti kirim ulang via endpoint HTTP
    $this->actingAs($this->keti)
        ->post(route('keti.reservations.checkin', $reservation), [
            'photo' => UploadedFile::fake()->image('perbaikan.jpg', 800, 600),
            'note' => 'Foto ulang lebih jelas',
        ])
        ->assertRedirect(route('keti.reservations.show', $reservation))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('toast.title', 'Bukti foto diperbarui');

    $refreshed = $checkin->fresh();
    expect($refreshed->verification_status)->toBe(CheckinVerificationStatus::Submitted)
        ->and($refreshed->review_note)->toBeNull()
        ->and($refreshed->reviewed_by)->toBeNull()
        ->and($refreshed->note)->toBe('Foto ulang lebih jelas')
        ->and($refreshed->photo_path)->not->toBe($oldPath);

    Storage::disk('local')->assertMissing($oldPath);
    Storage::disk('local')->assertExists($refreshed->photo_path);

    // Verifikasi jadwal terjadwal -> tidak dapat ditimpa Keti
    $scheduleRoom = Room::factory()->create(['name' => 'AE 303']);
    $session = meetingSession(
        [$this->classGroup],
        [
            'title' => 'Keamanan Informasi',
            'day_of_week' => 3,
            'start_minute' => 600,
            'end_minute' => 700,
            'room_id' => $scheduleRoom->id,
        ],
    );
    $scheduleCheckin = app(RoomCheckinService::class)->recordForScheduleSession(
        $session,
        CarbonImmutable::parse('2026-11-04'),
        $this->keti,
        UploadedFile::fake()->image('kinfo.jpg', 800, 600),
    );
    app(RoomCheckinService::class)->review($scheduleCheckin, $this->admin, CheckinVerificationStatus::Verified);

    expectDomainCode(
        fn () => app(RoomCheckinService::class)->recordForScheduleSession(
            $session,
            CarbonImmutable::parse('2026-11-04'),
            $this->keti,
            UploadedFile::fake()->image('timpa.jpg', 800, 600),
        ),
        'INVALID_STATUS_TRANSITION',
    );
});

test('guard pembebasan blok jadwal dan konsistensi lintas subsistem serta ruang terhapus atau ditutup', function () {
    $roomA = Room::factory()->create(['name' => 'AE 304']);
    $roomB = Room::factory()->create(['name' => 'AE 305']);
    $closedRoom = Room::factory()->create(['name' => 'AE 306']);

    $sessionToday = meetingSession(
        [$this->classGroup],
        [
            'title' => 'Sistem Terdistribusi',
            'day_of_week' => 3,
            'start_minute' => 780, // 13:00
            'end_minute' => 880,   // 14:40
            'room_id' => $roomA->id,
        ],
    );

    $otherClass = ClassGroup::factory()->create(['name' => 'PTIK C']);
    $otherKeti = User::factory()->approvedKeti($otherClass)->create();
    $checkedSession = meetingSession(
        [$otherClass],
        [
            'title' => 'Grafika Komputer',
            'day_of_week' => 3,
            'start_minute' => 590, // 09:50
            'end_minute' => 700,   // 11:40
            'room_id' => $roomB->id,
        ],
    );
    app(RoomCheckinService::class)->recordForScheduleSession(
        $checkedSession,
        CarbonImmutable::parse('2026-11-04'),
        $otherKeti,
        UploadedFile::fake()->image('grafika.jpg', 800, 600),
    );

    $closedSession = meetingSession(
        [$otherClass],
        [
            'title' => 'Komputasi Awan',
            'day_of_week' => 3,
            'start_minute' => 540, // 09:00
            'end_minute' => 640,   // 10:40
            'room_id' => $closedRoom->id,
        ],
    );
    app(RoomClosureService::class)->create(
        $closedRoom,
        CarbonImmutable::parse('2026-11-04 08:00'),
        CarbonImmutable::parse('2026-11-04 12:00'),
        'Perbaikan listrik',
        $this->admin,
    );

    $todayBlock = RoomBlock::query()
        ->where('source_type', RoomBlockSource::Schedule)
        ->where('source_id', $sessionToday->id)
        ->whereDate('start_at', '2026-11-04')
        ->sole();
    $nextWeekBlock = RoomBlock::query()
        ->where('source_type', RoomBlockSource::Schedule)
        ->where('source_id', $sessionToday->id)
        ->whereDate('start_at', '2026-11-11')
        ->sole();
    $checkedBlock = RoomBlock::query()
        ->where('source_type', RoomBlockSource::Schedule)
        ->where('source_id', $checkedSession->id)
        ->whereDate('start_at', '2026-11-04')
        ->sole();

    // Tolak blok pekan depan (bukan hari ini), blok yang sudah check-in, dan blok reservasi
    expectDomainCode(fn () => app(RoomCheckinService::class)->releaseScheduleBlock($nextWeekBlock, $this->admin, 'Bukan hari ini'), 'INVALID_STATUS_TRANSITION');
    expectDomainCode(fn () => app(RoomCheckinService::class)->releaseScheduleBlock($checkedBlock, $this->admin, 'Sudah check-in'), 'INVALID_STATUS_TRANSITION');

    $pastBlock = scheduleBlock($roomA, '2026-11-04 07:30', '2026-11-04 09:00');
    expectDomainCode(fn () => app(RoomCheckinService::class)->releaseScheduleBlock($pastBlock, $this->admin, 'Sudah lewat'), 'INVALID_STATUS_TRANSITION');

    $reservation = app(ReservationService::class)->create($otherKeti, $roomB, CarbonImmutable::parse('2026-11-04 15:00'), CarbonImmutable::parse('2026-11-04 16:00'), 'Diskusi', 10, (string) str()->uuid());
    expectDomainCode(fn () => app(RoomCheckinService::class)->releaseScheduleBlock($reservation->block, $this->admin, 'Reservasi'), 'INVALID_STATUS_TRANSITION');

    // Bebaskan blok hari ini yang valid
    app(RoomCheckinService::class)->releaseScheduleBlock($todayBlock, $this->admin, 'Dosen dinas luar');

    // Tidak bisa di-reschedule setelah dibebaskan admin
    $lecturer = Lecturer::factory()->create();
    $sessionToday->lecturers()->attach($lecturer->id, ['role' => TeachingRole::Lead->value]);
    expectDomainCode(
        fn () => app(MeetingRescheduleService::class)->makeOnline(
            $this->keti,
            $sessionToday->fresh(['participants', 'lecturers']),
            CarbonImmutable::parse('2026-11-04'),
            null,
            [$lecturer->id],
            'Coba online',
            (string) str()->uuid(),
        ),
        'INVALID_STATUS_TRANSITION',
    );

    // Konsistensi: kelas yang dibebaskan tetap bisa memesan ruang lain di jam 13:00
    $spareRoom = Room::factory()->create(['name' => 'AE 307']);
    $newBooking = app(ReservationService::class)->create(
        $this->keti,
        $spareRoom,
        CarbonImmutable::parse('2026-11-04 13:00'),
        CarbonImmutable::parse('2026-11-04 14:40'),
        'Diskusi / Kerja Kelompok',
        20,
        (string) str()->uuid(),
    );
    expect($newBooking->room_id)->toBe($spareRoom->id);

    // Rebuild jadwal tetap mempertahankan status released & is_active=false
    app(ScheduleBlockBuilder::class)->rebuild(officialVersion()->fresh());
    $rebuiltBlock = RoomBlock::query()
        ->where('source_type', RoomBlockSource::Schedule)
        ->where('source_id', $sessionToday->id)
        ->whereDate('start_at', '2026-11-04')
        ->sole();
    expect($rebuiltBlock->is_active)->toBeFalse()
        ->and($rebuiltBlock->released_at)->not->toBeNull()
        ->and($rebuiltBlock->release_reason)->toBe('Dosen dinas luar');

    // My Class menampilkan status released dan alasan pembebasan
    $this->actingAs($this->keti)
        ->get(route('keti.my-class', ['tanggal' => '2026-11-04']))
        ->assertOk()
        ->assertSee('Ruang dilepas admin')
        ->assertSee('Dosen dinas luar');

    // Notifikasi pembebasan mengarah ke My Class tanggal terkait
    $releaseNotif = AppNotification::query()
        ->where('user_id', $this->keti->id)
        ->where('type', 'room_block.released_by_admin')
        ->sole();
    $this->actingAs($this->keti)
        ->post(route('keti.notifications.read', $releaseNotif))
        ->assertRedirect(route('keti.my-class', ['tanggal' => '2026-11-04']));

    // Monitoring menampilkan 'released' & 'closed' serta filter needs_review
    $monitoringResp = $this->actingAs($this->admin)
        ->get(route('admin.monitoring.index', ['tanggal' => '2026-11-04']))
        ->assertOk()
        ->assertSee('Ruang dibebaskan')
        ->assertSee('Ruang ditutup');

    $items = $monitoringResp->viewData('items');
    expect($items->firstWhere('title', 'Sistem Terdistribusi')['checkin_status'])->toBe('released')
        ->and($items->firstWhere('title', 'Komputasi Awan')['checkin_status'])->toBe('closed')
        ->and($items->firstWhere('title', 'Komputasi Awan')['can_release'])->toBeFalse();

    // Soft-delete ruang historis tidak membuat halaman Monitoring Ruang crash 500
    $deletedRoom = Room::factory()->create(['name' => 'AE Historis']);
    scheduleBlock($deletedRoom, '2026-11-03 09:00', '2026-11-03 10:40');
    $deletedRoom->delete();

    $this->actingAs($this->admin)
        ->get(route('admin.monitoring.index', ['tanggal' => '2026-11-03']))
        ->assertOk()
        ->assertSee('AE Historis');
});
