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
use App\Services\Room\ReservationService;
use App\Services\Room\RoomCheckinService;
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
        ->assertSee('Terverifikasi Foto')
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
        ->assertHeader('Cache-Control', 'max-age=3600, private');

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
        ->assertHeader('Cache-Control', 'max-age=3600, private');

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

    // 2. Kuliah terjadwal mulai 09:50 dan sudah check-in (submitted -> masuk checked_in / verified)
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
            'checked_in' => 1,
            'overdue_checkin' => 1,
            'flagged' => 1,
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
    $checkinToFlag = app(RoomCheckinService::class)->recordForReservation(
        $reservation,
        $this->keti,
        UploadedFile::fake()->image('ulang.jpg', 800, 600),
    );

    $this->actingAs($this->admin)
        ->from(route('admin.monitoring.index'))
        ->post(route('admin.monitoring.review', $checkinToFlag), [
            'status' => CheckinVerificationStatus::Flagged->value,
            'review_note' => '',
        ])
        ->assertRedirect(route('admin.monitoring.index'))
        ->assertSessionHasErrors('review_note');

    $this->actingAs($this->admin)
        ->from(route('admin.monitoring.index'))
        ->post(route('admin.monitoring.review', $checkinToFlag), [
            'status' => CheckinVerificationStatus::Flagged->value,
            'review_note' => 'Foto buram dan bukan ruang AE 201',
        ])
        ->assertRedirect(route('admin.monitoring.index'))
        ->assertSessionHasNoErrors();

    expect($checkinToFlag->fresh()->verification_status)->toBe(CheckinVerificationStatus::Flagged)
        ->and($checkinToFlag->fresh()->review_note)->toBe('Foto buram dan bukan ruang AE 201')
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
        ->and($nextWeekBlock->fresh()->is_active)->toBeTrue()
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
});
