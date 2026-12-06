<?php

use App\Enums\IssueSeverity;
use App\Enums\ScheduleVersionStatus;
use App\Enums\SessionMode;
use App\Enums\SessionPhase;
use App\Models\Academic\ClassGroup;
use App\Models\Academic\CourseOffering;
use App\Models\Academic\Period;
use App\Models\Lecturer\LeadershipTerm;
use App\Models\Lecturer\Lecturer;
use App\Models\Lecturer\LecturerAvailability;
use App\Models\Lecturer\LecturerLoadTarget;
use App\Models\Lecturer\TeachingAssignment;
use App\Models\Reservation\Reservation;
use App\Models\Room\Room;
use App\Models\Room\RoomBlock;
use App\Models\Scheduling\ScheduleSession;
use App\Models\Scheduling\ScheduleVersion;
use App\Services\Scheduling\ScheduleValidator;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-04 10:00'));
    $this->period = Period::factory()->create();
    $this->draft = ScheduleVersion::factory()->for($this->period)->create(['status' => ScheduleVersionStatus::Draft, 'effective_from' => '2026-11-09']);
});

function draftSession(ScheduleVersion $draft, array $attributes = [], array $classes = [], array $lecturers = []): ScheduleSession
{
    $session = ScheduleSession::factory()->for($draft, 'version')->create($attributes);
    $session->participants()->sync(collect($classes)->pluck('id'));
    $session->lecturers()->sync(collect($lecturers)->mapWithKeys(fn ($lecturer) => [$lecturer->id => ['role' => 'lead']]));

    return $session;
}

function issueCodes(ScheduleVersion $draft): array
{
    return app(ScheduleValidator::class)->validate($draft)
        ->where('severity', IssueSeverity::Error)
        ->pluck('code')->sort()->values()->all();
}

test('draf tanpa bentrok tidak punya masalah wajib', function () {
    $room = Room::factory()->create();
    draftSession($this->draft, ['room_id' => $room->id, 'day_of_week' => 1, 'start_minute' => 450, 'end_minute' => 600], [ClassGroup::factory()->create()]);
    draftSession($this->draft, ['room_id' => $room->id, 'day_of_week' => 1, 'start_minute' => 600, 'end_minute' => 750], [ClassGroup::factory()->create()]);

    expect(issueCodes($this->draft))->toBe([]);
});

test('bentrok ruang, dosen, dan kelas pada jam yang beririsan menjadi masalah wajib', function () {
    $room = Room::factory()->create(['name' => 'AE 107']);
    $class = ClassGroup::factory()->create(['name' => 'Tekom C']);
    $lecturer = Lecturer::factory()->create();

    draftSession($this->draft, ['room_id' => $room->id, 'day_of_week' => 1, 'start_minute' => 450, 'end_minute' => 600], [$class], [$lecturer]);
    draftSession($this->draft, ['room_id' => $room->id, 'day_of_week' => 1, 'start_minute' => 550, 'end_minute' => 650], [$class], [$lecturer]);

    expect(issueCodes($this->draft))->toBe(['CLASS_CONFLICT', 'LECTURER_CONFLICT', 'ROOM_CONFLICT'])
        ->and($this->draft->issues()->blocking()->count())->toBe(3);
});

test('sesi online tidak bentrok ruang tetapi tetap diperiksa untuk dosen', function () {
    $lecturer = Lecturer::factory()->create();
    draftSession($this->draft, ['mode' => SessionMode::Online, 'room_id' => null, 'day_of_week' => 2, 'start_minute' => 450, 'end_minute' => 600], [], [$lecturer]);
    draftSession($this->draft, ['day_of_week' => 2, 'start_minute' => 500, 'end_minute' => 600], [], [$lecturer]);

    expect(issueCodes($this->draft))->toBe(['LECTURER_CONFLICT']);
});

test('sesi sebelum UTS dan setelah UTS pada jam sama tidak bentrok', function () {
    $room = Room::factory()->create();
    draftSession($this->draft, ['room_id' => $room->id, 'phase' => SessionPhase::BeforeUts]);
    draftSession($this->draft, ['room_id' => $room->id, 'phase' => SessionPhase::AfterUts]);

    expect(issueCodes($this->draft))->toBe([]);
});

test('dosen pimpinan pada hari Kamis ditolak selama masa jabatan', function () {
    $leader = Lecturer::factory()->create();
    LeadershipTerm::factory()->for($leader)->create(['valid_from' => '2025-01-01', 'valid_to' => null]);
    $formerLeader = Lecturer::factory()->create();
    LeadershipTerm::factory()->for($formerLeader)->create(['valid_from' => '2024-01-01', 'valid_to' => '2025-12-31']);
    $afterUtsLeader = Lecturer::factory()->create();
    LeadershipTerm::factory()->for($afterUtsLeader)->create(['valid_from' => '2026-11-01', 'valid_to' => null]);

    $this->draft->update(['effective_from' => '2026-09-01']);

    draftSession($this->draft, ['day_of_week' => 4], [], [$leader]);
    draftSession($this->draft, ['day_of_week' => 4, 'start_minute' => 780, 'end_minute' => 930], [], [$formerLeader]);
    draftSession($this->draft, ['day_of_week' => 4, 'start_minute' => 940, 'end_minute' => 1040, 'phase' => SessionPhase::BeforeUts], [], [$afterUtsLeader]);

    expect(issueCodes($this->draft))->toBe(['LEADERSHIP_THURSDAY']);
});

test('sesi Hubungi Dosen dan sesi luring tanpa ruang menjadi masalah wajib', function () {
    draftSession($this->draft, ['room_id' => null]);
    ScheduleSession::factory()->unscheduled()->for($this->draft, 'version')->create();

    expect(issueCodes($this->draft))->toBe(['SESSION_WITHOUT_ROOM', 'SESSION_WITHOUT_TIME']);
});

test('kapasitas kurang hanya peringatan selama kebijakan belum ditetapkan', function () {
    $room = Room::factory()->create(['capacity' => 30]);
    draftSession($this->draft, ['room_id' => $room->id], [ClassGroup::factory()->create(['student_count' => 40])]);
    draftSession($this->draft, ['room_id' => Room::factory()->create(['capacity' => null])->id, 'day_of_week' => 3], [ClassGroup::factory()->create(['student_count' => 40])]);

    $issues = app(ScheduleValidator::class)->validate($this->draft);

    expect($issues->pluck('code')->all())->toBe(['CAPACITY_EXCEEDED'])
        ->and($issues->first()->severity)->toBe(IssueSeverity::Warning);
});

test('sesi dengan lebih dari dua dosen memunculkan peringatan TEAM_EXCEEDS_LIMIT', function () {
    $lecturers = Lecturer::factory()->count(3)->create();
    draftSession($this->draft, [], [], $lecturers->all());

    $issues = app(ScheduleValidator::class)->validate($this->draft);

    expect($issues->pluck('code')->all())->toBe(['TEAM_EXCEEDS_LIMIT'])
        ->and($issues->first()->severity)->toBe(IssueSeverity::Warning);
});

test('beban melebihi maksimum hanya diperiksa bila maksimum sudah ditetapkan', function () {
    $lecturer = Lecturer::factory()->create();
    $offering = CourseOffering::factory()->for($this->period)->create();
    $offering->course->update(['sks' => 3]);
    draftSession($this->draft, ['course_offering_id' => $offering->id], [], [$lecturer]);

    expect(issueCodes($this->draft))->toBe([]);

    LecturerLoadTarget::create(['lecturer_id' => $lecturer->id, 'period_id' => $this->period->id, 'max_sks' => 2]);

    expect(issueCodes($this->draft->fresh()))->toBe(['LOAD_EXCEEDED']);
});

test('draf yang bentrok dengan reservasi aktif ditandai tanpa membatalkan reservasi', function () {
    $room = Room::factory()->create();
    $reservation = Reservation::factory()->for($room)->create(['start_at' => '2026-11-09 08:00', 'end_at' => '2026-11-09 09:00']);
    RoomBlock::factory()->for($room)->create(['start_at' => '2026-11-09 08:00', 'end_at' => '2026-11-09 09:00', 'source_id' => $reservation->id]);

    draftSession($this->draft, ['room_id' => $room->id, 'day_of_week' => 1, 'start_minute' => 450, 'end_minute' => 600]);

    expect(issueCodes($this->draft))->toBe(['RESERVATION_CONFLICT'])
        ->and($reservation->fresh()->status->value)->toBe('booked');
});

test('pemeriksaan ulang mengganti masalah lama yang sudah diperbaiki', function () {
    $room = Room::factory()->create();
    $first = draftSession($this->draft, ['room_id' => $room->id]);
    $second = draftSession($this->draft, ['room_id' => $room->id]);

    expect(issueCodes($this->draft))->toBe(['ROOM_CONFLICT']);

    $second->update(['day_of_week' => 2]);

    expect(issueCodes($this->draft->fresh()))->toBe([])
        ->and($this->draft->issues()->count())->toBe(0);
});

test('beban pengajar tim memakai bobot mata kuliah sekali per penawaran', function () {
    $lead = Lecturer::factory()->create();
    $partner = Lecturer::factory()->create();
    $offering = CourseOffering::factory()->for($this->period)->create();
    $offering->course->update(['sks' => 3]);
    foreach ([$lead, $partner] as $lecturer) {
        TeachingAssignment::factory()->for($offering, 'courseOffering')->for($lecturer)->create(['credited_sks' => 1.5]);
        LecturerLoadTarget::create(['lecturer_id' => $lecturer->id, 'period_id' => $this->period->id, 'max_sks' => 3]);
    }
    draftSession($this->draft, ['course_offering_id' => $offering->id, 'day_of_week' => 1], [], [$lead, $partner]);
    draftSession($this->draft, ['course_offering_id' => $offering->id, 'day_of_week' => 2], [], [$lead, $partner]);

    expect(issueCodes($this->draft))->toBe([]);
    $lead->loadTargets()->update(['max_sks' => 2]);
    expect(issueCodes($this->draft->fresh()))->toBe(['LOAD_EXCEEDED']);
});

test('sesi tanpa penawaran mata kuliah tidak dianggap lolos pemeriksaan beban maksimum', function () {
    $lead = Lecturer::factory()->create();
    $partner = Lecturer::factory()->create();
    LecturerLoadTarget::create(['lecturer_id' => $lead->id, 'period_id' => $this->period->id, 'max_sks' => 2]);
    draftSession($this->draft, ['course_offering_id' => null], [], [$lead, $partner]);

    expect(issueCodes($this->draft))->toBe(['LOAD_UNCONFIRMED']);
});

test('maksimum beban memakai SKS semester untuk tim 7 + 7', function () {
    $lead = Lecturer::factory()->create();
    $partner = Lecturer::factory()->create();
    $offering = CourseOffering::factory()->for($this->period)->create();
    $offering->course->update(['sks' => 2]);
    TeachingAssignment::factory()->for($offering, 'courseOffering')->for($lead)->create([
        'phase' => SessionPhase::BeforeUts,
        'credited_sks' => 1,
    ]);
    TeachingAssignment::factory()->for($offering, 'courseOffering')->for($partner)->create([
        'phase' => SessionPhase::AfterUts,
        'role' => 'partner',
    ]);
    $lead->loadTargets()->create(['period_id' => $this->period->id, 'max_sks' => 1]);
    $partner->loadTargets()->create(['period_id' => $this->period->id, 'max_sks' => 2]);
    draftSession($this->draft, ['course_offering_id' => $offering->id, 'phase' => SessionPhase::BeforeUts], [], [$lead]);
    draftSession($this->draft, ['course_offering_id' => $offering->id, 'phase' => SessionPhase::AfterUts], [], [$partner]);

    expect(issueCodes($this->draft))->toBe(['LOAD_EXCEEDED']);
    $lead->loadTargets()->update(['max_sks' => 2]);
    expect(issueCodes($this->draft->fresh()))->toBe([]);
});

test('sesi sebelum dan setelah UTS membutuhkan kalender UTS sebelum ditetapkan', function () {
    $this->period->update(['uts_start' => null, 'uts_end' => null]);
    draftSession($this->draft, ['phase' => SessionPhase::BeforeUts]);

    expect(issueCodes($this->draft))->toBe(['UTS_CALENDAR_MISSING']);
});

test('jadwal yang memakai ruang ditutup atau dosen tidak tersedia memiliki masalah wajib', function () {
    $lecturer = Lecturer::factory()->create();
    $room = Room::factory()->create();
    RoomBlock::factory()->for($room)->create(['source_type' => 'closure', 'start_at' => '2026-11-09 07:30', 'end_at' => '2026-11-09 12:30']);
    LecturerAvailability::create(['lecturer_id' => $lecturer->id, 'period_id' => $this->period->id, 'day_of_week' => 1,
        'start_minute' => 450, 'end_minute' => 500, 'type' => 'unavailable']);
    draftSession($this->draft, ['room_id' => $room->id], [], [$lecturer]);

    expect(issueCodes($this->draft))->toBe(['LECTURER_UNAVAILABLE', 'ROOM_CLOSED']);
});

test('toleransi draf menurunkan bentrok ruang, dosen, dan beban SKS menjadi peringatan tanpa memengaruhi draf lain', function () {
    $room = Room::factory()->create(['name' => 'AE 107', 'capacity' => 100]);
    $lecturer = Lecturer::factory()->create();
    $offering = CourseOffering::factory()->for($this->period)->create();
    $offering->course->update(['sks' => 3]);
    $lecturer->loadTargets()->create(['period_id' => $this->period->id, 'max_sks' => 2]);

    draftSession($this->draft, ['room_id' => $room->id, 'day_of_week' => 1, 'start_minute' => 450, 'end_minute' => 600, 'course_offering_id' => $offering->id], [ClassGroup::factory()->create()], [$lecturer]);
    draftSession($this->draft, ['room_id' => $room->id, 'day_of_week' => 1, 'start_minute' => 500, 'end_minute' => 650, 'course_offering_id' => $offering->id], [ClassGroup::factory()->create()], [$lecturer]);

    expect(issueCodes($this->draft))->toBe(['LECTURER_CONFLICT', 'LOAD_EXCEEDED', 'ROOM_CONFLICT']);

    $this->draft->update(['allow_conflicts' => true]);

    $issues = app(ScheduleValidator::class)->validate($this->draft->fresh());

    expect($issues->where('severity', IssueSeverity::Error))->toBeEmpty()
        ->and($issues->where('severity', IssueSeverity::Warning)->pluck('code')->sort()->values()->all())
        ->toBe(['LECTURER_CONFLICT', 'LOAD_EXCEEDED', 'ROOM_CONFLICT']);
});

test('kelas mengulang seperti PTIK U 21 bebas bentrok kelas saat terpasang di jam sama, sedangkan kelas reguler tetap bentrok', function () {
    $repeat = ClassGroup::factory()->create(['name' => 'PTIK U 21', 'student_count' => 10]);
    $regularA = ClassGroup::factory()->create(['name' => 'PTIK A 2024', 'student_count' => 30]);
    $regularB = ClassGroup::factory()->create(['name' => 'PTIK B 2024', 'student_count' => 30]);
    $room1 = Room::factory()->create(['name' => 'AE 101', 'capacity' => 50]);
    $room2 = Room::factory()->create(['name' => 'AE 102', 'capacity' => 50]);

    expect(ClassGroup::isRepeatClass('PTIK U 21'))->toBeTrue()
        ->and(ClassGroup::isRepeatClass('TEKOM U 2022'))->toBeTrue()
        ->and(ClassGroup::isRepeatClass('PTIK ULANG 2023'))->toBeTrue()
        ->and(ClassGroup::isRepeatClass('PTIK A 2024'))->toBeFalse();

    draftSession($this->draft, ['title' => 'Basis Data', 'room_id' => $room1->id, 'day_of_week' => 1, 'start_minute' => 450, 'end_minute' => 600], [$regularA, $repeat], [Lecturer::factory()->create()]);
    draftSession($this->draft, ['title' => 'Basis Data', 'room_id' => $room2->id, 'day_of_week' => 1, 'start_minute' => 450, 'end_minute' => 600], [$regularB, $repeat], [Lecturer::factory()->create()]);

    expect(issueCodes($this->draft))->toBe([]);

    draftSession($this->draft, ['title' => 'Sistem Operasi', 'room_id' => Room::factory()->create()->id, 'day_of_week' => 1, 'start_minute' => 500, 'end_minute' => 650], [$regularA], [Lecturer::factory()->create()]);

    expect(issueCodes($this->draft->fresh()))->toBe(['CLASS_CONFLICT']);
});

test('kapasitas ruang membagi jumlah mahasiswa kelas mengulang yang ikut pada k lebih dari satu sesi MK yang sama', function () {
    $repeat = ClassGroup::factory()->create(['name' => 'PTIK U 21', 'student_count' => 20]);
    $regA = ClassGroup::factory()->create(['name' => 'PTIK A 2024', 'student_count' => 30]);
    $regB = ClassGroup::factory()->create(['name' => 'PTIK B 2024', 'student_count' => 35]);
    $roomA = Room::factory()->create(['name' => 'AE 101', 'capacity' => 40]);
    $roomB = Room::factory()->create(['name' => 'AE 102', 'capacity' => 40]);

    // k = 2 sesi untuk "Pemrograman Web" => kontribusi PTIK U 21 = ceil(20 / 2) = 10 per sesi.
    // Sesi A: 30 + 10 = 40 (pas kapasitas 40 -> tidak error/warning).
    // Sesi B: 35 + 10 = 45 (> 40 -> CAPACITY_EXCEEDED).
    $sessionA = draftSession($this->draft, ['title' => 'Pemrograman Web', 'room_id' => $roomA->id, 'day_of_week' => 1], [$regA, $repeat], [Lecturer::factory()->create()]);
    $sessionB = draftSession($this->draft, ['title' => 'Pemrograman Web', 'room_id' => $roomB->id, 'day_of_week' => 2], [$regB, $repeat], [Lecturer::factory()->create()]);

    $capacityIssues = app(ScheduleValidator::class)->validate($this->draft)
        ->where('code', 'CAPACITY_EXCEEDED')
        ->values();

    expect($capacityIssues)->toHaveCount(1)
        ->and($capacityIssues->first()->session_ids)->toBe([$sessionB->id])
        ->and($capacityIssues->first()->message)->toContain('45 mahasiswa')
        ->and($sessionA->id)->not->toBe($sessionB->id);
});

test('validator menyarankan penggabungan untuk sesi paralel beda ruang (JOINT_CANDIDATE) dan kelas mengulang terpisah (REPEAT_MERGE_SUGGESTION)', function () {
    $lead = Lecturer::factory()->create();
    $regA = ClassGroup::factory()->create(['name' => 'PTIK A 2024']);
    $regB = ClassGroup::factory()->create(['name' => 'PTIK B 2024']);
    $repeat = ClassGroup::factory()->create(['name' => 'PTIK U 21']);
    $room1 = Room::factory()->create(['name' => 'AE 104']);
    $room2 = Room::factory()->create(['name' => 'AE 105']);

    $sA = draftSession($this->draft, ['title' => 'Algoritma', 'room_id' => $room1->id, 'day_of_week' => 1, 'start_minute' => 450, 'end_minute' => 600], [$regA], [$lead]);
    $sB = draftSession($this->draft, ['title' => 'Algoritma', 'room_id' => $room2->id, 'day_of_week' => 1, 'start_minute' => 450, 'end_minute' => 600], [$regB], [$lead]);
    $sRepeat = draftSession($this->draft, ['title' => 'Algoritma', 'mode' => SessionMode::Unscheduled, 'room_id' => null, 'day_of_week' => null, 'start_minute' => null, 'end_minute' => null], [$repeat], [$lead]);

    $issues = app(ScheduleValidator::class)->validate($this->draft);
    $joint = $issues->firstWhere('code', 'JOINT_CANDIDATE');
    $repeatSuggestion = $issues->firstWhere('code', 'REPEAT_MERGE_SUGGESTION');

    expect($joint)->not->toBeNull()
        ->and($joint->severity)->toBe(IssueSeverity::Warning)
        ->and($joint->session_ids)->toBe([$sA->id, $sB->id])
        ->and($repeatSuggestion)->not->toBeNull()
        ->and($repeatSuggestion->severity)->toBe(IssueSeverity::Warning)
        ->and($repeatSuggestion->session_ids)->toBe([$sRepeat->id, $sA->id]);
});

test('validator tidak crash 500 saat ruang sesi di-soft-delete atau nonaktif dan melaporkan ROOM_UNAVAILABLE', function () {
    $deletedRoom = Room::factory()->create(['name' => 'AE 999', 'capacity' => 40]);
    $classA = ClassGroup::factory()->create(['student_count' => 30]);
    $classB = ClassGroup::factory()->create(['student_count' => 30]);

    // Dua sesi pada ruang yang sama + reservasi aktif pada ruang yang sama, lalu ruang di-soft-delete.
    draftSession($this->draft, ['room_id' => $deletedRoom->id, 'day_of_week' => 1, 'start_minute' => 450, 'end_minute' => 600], [$classA]);
    draftSession($this->draft, ['room_id' => $deletedRoom->id, 'day_of_week' => 1, 'start_minute' => 450, 'end_minute' => 600], [$classB]);
    $reservation = Reservation::factory()->for($deletedRoom)->create(['start_at' => '2026-11-09 08:00', 'end_at' => '2026-11-09 09:00']);
    RoomBlock::factory()->for($deletedRoom)->create(['start_at' => '2026-11-09 08:00', 'end_at' => '2026-11-09 09:00', 'source_id' => $reservation->id]);

    $deletedRoom->delete();

    $issues = app(ScheduleValidator::class)->validate($this->draft->fresh());

    expect($issues->where('code', 'ROOM_UNAVAILABLE'))->toHaveCount(2)
        ->and($issues->where('code', 'ROOM_CONFLICT'))->toHaveCount(1)
        ->and($issues->where('code', 'RESERVATION_CONFLICT'))->toHaveCount(2);
});

test('lecturerLoad menghitung semua sesi tanpa penawaran dan menyelaraskan beban sesi gabungan multi-kelas', function () {
    $lecturer = Lecturer::factory()->create();
    LecturerLoadTarget::create(['lecturer_id' => $lecturer->id, 'period_id' => $this->period->id, 'max_sks' => 4]);

    // 3 sesi tanpa course_offering_id harus dilaporkan sebagai 3 penawaran (bukan 1).
    draftSession($this->draft, ['course_offering_id' => null, 'day_of_week' => 1, 'start_minute' => 450, 'end_minute' => 550], [], [$lecturer]);
    draftSession($this->draft, ['course_offering_id' => null, 'day_of_week' => 2, 'start_minute' => 450, 'end_minute' => 550], [], [$lecturer]);
    draftSession($this->draft, ['course_offering_id' => null, 'day_of_week' => 3, 'start_minute' => 450, 'end_minute' => 550], [], [$lecturer]);

    $issues = app(ScheduleValidator::class)->validate($this->draft->fresh());
    $unconfirmed = $issues->firstWhere('code', 'LOAD_UNCONFIRMED');

    expect($unconfirmed)->not->toBeNull()
        ->and($unconfirmed->message)->toContain('3 penawaran');

    // Sesi gabungan 2 kelas yang masing-masing punya CourseOffering 3 SKS -> total 6 SKS > max 4 SKS.
    $draftJoint = ScheduleVersion::factory()->for($this->period)->create(['status' => ScheduleVersionStatus::Draft, 'effective_from' => '2026-11-09']);
    $classA = ClassGroup::factory()->create(['name' => 'PTIK A 2025']);
    $classB = ClassGroup::factory()->create(['name' => 'PTIK B 2025']);
    $offeringA = CourseOffering::factory()->for($this->period)->for($classA, 'classGroup')->create();
    $offeringA->course->update(['sks' => 3]);
    CourseOffering::factory()->for($this->period)->for($offeringA->course)->for($classB, 'classGroup')->create();

    draftSession($draftJoint, ['course_offering_id' => $offeringA->id, 'day_of_week' => 1, 'start_minute' => 450, 'end_minute' => 600], [$classA, $classB], [$lecturer]);

    expect(issueCodes($draftJoint->fresh()))->toBe(['LOAD_EXCEEDED']);
});

test('empat mata kuliah di hari sama untuk kelas reguler atau konsentrasi wajib memicu CLASS_DAILY_LIMIT_EXCEEDED', function () {
    $regular = ClassGroup::factory()->create(['name' => 'TEKOM SC-C 2024', 'student_count' => 30]);
    $room = Room::factory()->create(['capacity' => 50]);

    expect($regular->isElective())->toBeFalse()
        ->and($regular->isExemptFromDailyLimit())->toBeFalse();

    foreach ([
        [450, 550],
        [550, 650],
        [650, 750],
        [800, 900],
    ] as [$start, $end]) {
        draftSession(
            $this->draft,
            ['room_id' => $room->id, 'day_of_week' => 1, 'start_minute' => $start, 'end_minute' => $end],
            [$regular],
            [Lecturer::factory()->create()],
        );
    }

    $issues = app(ScheduleValidator::class)->validate($this->draft->fresh());
    $dailyErrors = $issues->where('code', 'CLASS_DAILY_LIMIT_EXCEEDED')->values();

    expect($dailyErrors)->toHaveCount(1)
        ->and($dailyErrors->first()->severity)->toBe(IssueSeverity::Error)
        ->and($dailyErrors->first()->session_ids)->toHaveCount(4)
        ->and($dailyErrors->first()->message)->toContain('TEKOM SC-C 2024 memiliki 4 mata kuliah pada hari Senin WITA (batas maksimal 3 MK/hari).')
        ->and($issues->where('code', 'CLASS_DAILY_LOAD_HIGH'))->toHaveCount(0);
});

test('tiga mata kuliah di hari sama untuk kelas reguler memicu peringatan CLASS_DAILY_LOAD_HIGH tanpa masalah wajib', function () {
    $regular = ClassGroup::factory()->create(['name' => 'TEKOM A 2025', 'student_count' => 30]);
    $room = Room::factory()->create(['capacity' => 50]);

    foreach ([
        [450, 550],
        [550, 650],
        [650, 750],
    ] as [$start, $end]) {
        draftSession(
            $this->draft,
            ['room_id' => $room->id, 'day_of_week' => 2, 'start_minute' => $start, 'end_minute' => $end],
            [$regular],
            [Lecturer::factory()->create()],
        );
    }

    $issues = app(ScheduleValidator::class)->validate($this->draft->fresh());

    expect($issues->where('severity', IssueSeverity::Error))->toHaveCount(0)
        ->and($issues->where('code', 'CLASS_DAILY_LOAD_HIGH'))->toHaveCount(1)
        ->and($issues->firstWhere('code', 'CLASS_DAILY_LOAD_HIGH')->severity)->toBe(IssueSeverity::Warning)
        ->and($issues->firstWhere('code', 'CLASS_DAILY_LOAD_HIGH')->session_ids)->toHaveCount(3)
        ->and($issues->firstWhere('code', 'CLASS_DAILY_LOAD_HIGH')->message)->toContain('TEKOM A 2025 memiliki 3 mata kuliah pada hari Selasa WITA (disarankan maksimal 2 MK/hari).');
});

test('kelas pilihan dan kelas mengulang dikecualikan dari batas beban mata kuliah harian', function () {
    $elective = ClassGroup::factory()->create(['name' => 'PTIK Pilihan A 2024', 'student_count' => 25]);
    $repeat = ClassGroup::factory()->create(['name' => 'PTIK ULANG 2025', 'student_count' => 20]);
    $room = Room::factory()->create(['capacity' => 50]);

    expect(ClassGroup::isElectiveClass('PTIK Pilihan A 2024'))->toBeTrue()
        ->and(ClassGroup::isElectiveClass('TEKOM Pilihan B 2024'))->toBeTrue()
        ->and(ClassGroup::isElectiveClass('TEKOM SC-C 2024'))->toBeFalse()
        ->and($elective->isExemptFromDailyLimit())->toBeTrue()
        ->and($repeat->isExemptFromDailyLimit())->toBeTrue();

    foreach ([
        [450, 550],
        [550, 650],
        [650, 750],
        [800, 900],
    ] as [$start, $end]) {
        draftSession(
            $this->draft,
            ['room_id' => $room->id, 'day_of_week' => 1, 'start_minute' => $start, 'end_minute' => $end],
            [$elective],
            [Lecturer::factory()->create()],
        );
        draftSession(
            $this->draft,
            ['room_id' => Room::factory()->create(['capacity' => 50])->id, 'day_of_week' => 2, 'start_minute' => $start, 'end_minute' => $end],
            [$repeat],
            [Lecturer::factory()->create()],
        );
    }

    $issues = app(ScheduleValidator::class)->validate($this->draft->fresh());

    expect($issues)->toHaveCount(0);
});

test('dua mata kuliah sebelum UTS dan dua mata kuliah setelah UTS pada hari sama tidak dihitung empat mata kuliah', function () {
    $regular = ClassGroup::factory()->create(['name' => 'PTIK A 2025', 'student_count' => 30]);
    $room = Room::factory()->create(['capacity' => 50]);

    foreach ([
        [SessionPhase::BeforeUts, 450, 550],
        [SessionPhase::BeforeUts, 550, 650],
        [SessionPhase::AfterUts, 450, 550],
        [SessionPhase::AfterUts, 550, 650],
    ] as [$phase, $start, $end]) {
        draftSession(
            $this->draft,
            ['room_id' => $room->id, 'day_of_week' => 3, 'start_minute' => $start, 'end_minute' => $end, 'phase' => $phase],
            [$regular],
            [Lecturer::factory()->create()],
        );
    }

    $issues = app(ScheduleValidator::class)->validate($this->draft->fresh());

    expect($issues)->toHaveCount(0);
});

test('sesi Full yang memicu batas harian hanya menghasilkan satu temuan per hari dan dunia lebih berat menekan peringatan dunia lain', function () {
    $regular = ClassGroup::factory()->create(['name' => 'PTIK B 2025', 'student_count' => 30]);
    $room = Room::factory()->create(['capacity' => 50]);

    // 3 sesi Full + 1 sesi BeforeUts pada hari yang sama:
    // before = 4 (> max 3) -> Error, after = 3 (> ideal 2) -> tidak boleh memicu CLASS_DAILY_LOAD_HIGH terpisah.
    $fullOne = draftSession($this->draft, ['room_id' => $room->id, 'day_of_week' => 1, 'start_minute' => 450, 'end_minute' => 550, 'phase' => SessionPhase::Full], [$regular], [Lecturer::factory()->create()]);
    $fullTwo = draftSession($this->draft, ['room_id' => $room->id, 'day_of_week' => 1, 'start_minute' => 550, 'end_minute' => 650, 'phase' => SessionPhase::Full], [$regular], [Lecturer::factory()->create()]);
    $fullThree = draftSession($this->draft, ['room_id' => $room->id, 'day_of_week' => 1, 'start_minute' => 650, 'end_minute' => 750, 'phase' => SessionPhase::Full], [$regular], [Lecturer::factory()->create()]);
    $beforeExtra = draftSession($this->draft, ['room_id' => $room->id, 'day_of_week' => 1, 'start_minute' => 800, 'end_minute' => 900, 'phase' => SessionPhase::BeforeUts], [$regular], [Lecturer::factory()->create()]);

    $issues = app(ScheduleValidator::class)->validate($this->draft->fresh());
    $dailyErrors = $issues->where('code', 'CLASS_DAILY_LIMIT_EXCEEDED')->values();

    expect($dailyErrors)->toHaveCount(1)
        ->and($dailyErrors->first()->session_ids)->toBe([$fullOne->id, $fullTwo->id, $fullThree->id, $beforeExtra->id])
        ->and($issues->where('code', 'CLASS_DAILY_LOAD_HIGH'))->toHaveCount(0);
});
