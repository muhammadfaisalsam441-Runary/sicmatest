<?php

use App\Enums\LecturerProfileStatus;
use App\Enums\RoomBlockSource;
use App\Enums\RoomType;
use App\Models\Academic\Period;
use App\Models\Lecturer\LeadershipTerm;
use App\Models\Lecturer\Lecturer;
use App\Models\Lecturer\LecturerLoadTarget;
use App\Models\Room\Building;
use App\Models\Room\Room;
use App\Models\Room\RoomBlock;
use App\Models\Room\RoomClosure;
use App\Models\User\User;
use App\Services\Room\ReservationService;
use App\Services\Room\RoomService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo(CarbonImmutable::parse('2026-11-04 10:00'));
    $this->admin = User::factory()->admin()->create(['name' => 'Admin Audit']);
});

test('penutupan berulang mempertahankan days_of_week saat validasi gagal dan tidak membalik pilihan hari', function () {
    $room = Room::factory()->create(['name' => 'Lab Audit 1']);

    // Gagal validasi dengan days_of_week [1,2,3,4] dan end_time <= start_time
    $this->actingAs($this->admin)
        ->from(route('admin.rooms.index'))
        ->post(route('admin.closures.store'), [
            'form' => 'closure',
            'mode' => 'recurring',
            'room_id' => $room->id,
            'start_date' => '2026-11-04',
            'end_date' => '2026-11-10',
            'start_time' => '12:00',
            'end_time' => '07:30',
            'days_of_week' => [1, 2, 3, 4],
            'reason' => 'Perawatan rutin',
        ])
        ->assertRedirect(route('admin.rooms.index'))
        ->assertSessionHasErrors('end_time');

    $this->actingAs($this->admin)
        ->get(route('admin.rooms.index'))
        ->assertOk()
        ->assertSee('setClosureDay(', false)
        ->assertDontSee('toggleClosureDay(', false)
        ->assertSee('\u0022closureDays\u0022:[1,2,3,4]', false);

    // Gagal validasi saat days_of_week kosong tidak boleh fallback ke [1,2,3,4,5]
    $this->actingAs($this->admin)
        ->from(route('admin.rooms.index'))
        ->post(route('admin.closures.store'), [
            'form' => 'closure',
            'mode' => 'recurring',
            'room_id' => $room->id,
            'start_date' => '2026-11-04',
            'end_date' => '2026-11-10',
            'start_time' => '07:30',
            'end_time' => '12:00',
            'reason' => 'Tanpa hari',
        ])
        ->assertRedirect(route('admin.rooms.index'))
        ->assertSessionHasErrors('days_of_week');

    $this->actingAs($this->admin)
        ->get(route('admin.rooms.index'))
        ->assertOk()
        ->assertSee('\u0022closureDays\u0022:[]', false);
});

test('pintasan tambah ruang menjaga modal tetap terbuka dan penutupan sekali mendatang tampil di upcomingClosures', function () {
    $room = Room::factory()->create(['name' => 'AE 305']);

    $this->actingAs($this->admin)
        ->get(route('admin.rooms.index', ['tambah' => 1]))
        ->assertOk()
        ->assertSee('data-open-add="true"', false)
        ->assertSee('\u0022formModalOpen\u0022:true', false);

    // Jadwalkan penutupan sekali di masa mendatang (besok)
    $this->actingAs($this->admin)
        ->post(route('admin.closures.store'), [
            'form' => 'closure',
            'mode' => 'once',
            'room_id' => $room->id,
            'start_at' => '2026-11-05 08:00',
            'end_at' => '2026-11-05 12:00',
            'reason' => 'Pengecatan dinding terjadwal',
        ])
        ->assertRedirect(route('admin.rooms.index'))
        ->assertSessionHas('toast.type', 'success');

    $closure = RoomClosure::query()->whereBelongsTo($room)->sole();

    $response = $this->actingAs($this->admin)
        ->get(route('admin.rooms.index'))
        ->assertOk()
        ->assertSee('Penutupan Ruang Terjadwal (Mendatang)')
        ->assertSee('Pengecatan dinding terjadwal');

    expect($response->viewData('closedRoomsCount'))->toBe(0)
        ->and($response->viewData('upcomingClosures')->contains('id', $closure->id))->toBeTrue();
});

test('RoomService::delete membersihkan penutupan & blok closure serta membebaskan kode ruang untuk dipakai ulang', function () {
    $room = Room::factory()->create(['name' => 'AE 109', 'code' => 'AE-109']);

    // Buat penutupan sekali aktif & penutupan berulang
    $this->actingAs($this->admin)
        ->post(route('admin.closures.store'), [
            'mode' => 'once',
            'room_id' => $room->id,
            'start_at' => '2026-11-04 08:00',
            'end_at' => '2026-11-04 16:00',
            'reason' => 'Perbaikan AC',
        ])
        ->assertRedirect(route('admin.rooms.index'));

    $this->actingAs($this->admin)
        ->post(route('admin.closures.store'), [
            'mode' => 'recurring',
            'room_id' => $room->id,
            'start_date' => '2026-11-04',
            'end_date' => '2026-11-11',
            'start_time' => '07:30',
            'end_time' => '12:00',
            'days_of_week' => [1, 2, 3, 4, 5],
            'reason' => 'Aturan berulang',
        ])
        ->assertRedirect(route('admin.rooms.index'));

    $this->actingAs($this->admin)
        ->delete(route('admin.rooms.destroy', $room), ['reason' => 'Alih fungsi'])
        ->assertRedirect(route('admin.rooms.index'))
        ->assertSessionHas('toast.type', 'success');

    expect($room->fresh()->trashed())->toBeTrue()
        ->and(RoomClosure::query()->where('room_id', $room->id)->count())->toBe(0)
        ->and(RoomBlock::query()->where('room_id', $room->id)->where('source_type', RoomBlockSource::Closure)->where('is_active', true)->count())->toBe(0);

    $index = $this->actingAs($this->admin)->get(route('admin.rooms.index'))->assertOk();
    expect($index->viewData('closedRoomsCount'))->toBe(0)
        ->and($index->viewData('recurringClosures'))->toHaveCount(0);

    // Nama/kode yang sama dapat dibuat ulang tanpa bentrok dengan baris soft-deleted
    $this->actingAs($this->admin)
        ->post(route('admin.rooms.store'), [
            'form' => 'add',
            'name' => 'AE 109',
            'type' => RoomType::Classroom->value,
            'capacity' => 40,
        ])
        ->assertRedirect(route('admin.rooms.index'))
        ->assertSessionHasNoErrors();

    expect(Room::query()->where('code', 'AE-109')->exists())->toBeTrue();
});

test('ClosureController menangani pratinjau dampak ketika classGroup reservasi sudah soft-deleted tanpa HTTP 500', function () {
    officialVersion();
    $room = Room::factory()->create(['name' => 'AE 202']);
    $keti = User::factory()->approvedKeti()->create();

    $reservation = app(ReservationService::class)->create(
        $keti,
        $room,
        CarbonImmutable::parse('2026-11-05 09:00'),
        CarbonImmutable::parse('2026-11-05 10:40'),
        'Diskusi kelompok',
        25,
        'soft-deleted-classgroup-impact',
    );

    // Arsipkan (soft-delete) kelas yang punya reservasi aktif
    $classGroup = $reservation->classGroup;
    $classGroup->update(['name' => 'PTIK-A 2022']);
    $classGroup->delete();

    $this->actingAs($this->admin)
        ->from(route('admin.rooms.index'))
        ->post(route('admin.closures.store'), [
            'form' => 'closure',
            'mode' => 'once',
            'room_id' => $room->id,
            'start_at' => '2026-11-05 08:00',
            'end_at' => '2026-11-05 12:00',
            'reason' => 'Perawatan proyektor',
        ])
        ->assertRedirect(route('admin.rooms.index'))
        ->assertSessionHas('closure_impact', fn (array $impact): bool => count($impact) === 1 && $impact[0]['class'] === 'PTIK-A 2022');
});

test('RoomService::bulkUpdate menghindari collision kode unik dan buildingId tidak menggabungkan gedung berbeda berawalan sama', function () {
    $roomA = Room::factory()->create(['name' => 'Ruang Lama', 'code' => 'RUANG-LAMA']);
    // Pre-seed kode 'LAB-KOM' dan 'LAB-KOM-{id}' agar collision dua lapis terjadi
    Room::factory()->create(['name' => 'Lab Kom Existing', 'code' => 'LAB-KOM']);
    Room::factory()->create(['name' => 'Lab Kom Collision', 'code' => 'LAB-KOM-'.$roomA->id]);

    $count = app(RoomService::class)->bulkUpdate([
        [
            'id' => $roomA->id,
            'name' => 'Lab Kom',
            'type' => RoomType::Lab->value,
            'building' => 'Gedung Laboratorium Komputer A',
            'floor' => 1,
            'capacity' => 30,
        ],
    ]);

    expect($count)->toBe(1)
        ->and($roomA->fresh()->code)->toBe('LAB-KOM-'.$roomA->id.'-2');

    // Gedung dengan prefix > 20 karakter yang sama tidak boleh tergabung
    $roomB = app(RoomService::class)->save(null, [
        'name' => 'Lab Baru B',
        'code' => 'LAB-BARU-B',
        'type' => RoomType::Lab->value,
        'building' => 'Gedung Laboratorium Komputer B',
    ], []);

    expect(Building::query()->whereIn('name', ['Gedung Laboratorium Komputer A', 'Gedung Laboratorium Komputer B'])->count())->toBe(2)
        ->and($roomA->fresh()->building_id)->not->toBe($roomB->building_id);
});

test('bulkUpdate ruang menolak duplikat nama dan mempertahankan old payload serta batch selectedIds bertipe integer', function () {
    $room1 = Room::factory()->create(['name' => 'Ruang Satu', 'code' => 'RUANG-SATU', 'type' => RoomType::Workshop, 'is_bookable' => false]);
    $room2 = Room::factory()->create(['name' => 'Ruang Dua', 'code' => 'RUANG-DUA']);

    // Tampilan status is_bookable=false & tipe Workshop
    $this->actingAs($this->admin)
        ->get(route('admin.rooms.index'))
        ->assertOk()
        ->assertSee('Tidak dapat dipesan')
        ->assertSee('Bengkel');

    // Bulk update duplikat nama
    $this->actingAs($this->admin)
        ->from(route('admin.rooms.index'))
        ->put(route('admin.rooms.bulk-update'), [
            'form' => 'bulk_rooms',
            'rooms' => [
                ['id' => $room1->id, 'name' => 'Ruang Kembar', 'type' => 'classroom', 'capacity' => 30],
                ['id' => $room2->id, 'name' => 'Ruang Kembar', 'type' => 'classroom', 'capacity' => 30],
            ],
        ])
        ->assertRedirect(route('admin.rooms.index'))
        ->assertSessionHasErrors('rooms.1.name');

    $indexAfterBulk = $this->actingAs($this->admin)->get(route('admin.rooms.index'))->assertOk();
    expect($indexAfterBulk->viewData('roomsPayload')[$room2->id]['name'])->toBe('Ruang Kembar');

    // Batch capacity error menjaga selectedIds sebagai integer (bukan string)
    $this->actingAs($this->admin)
        ->from(route('admin.rooms.index'))
        ->post(route('admin.rooms.batch'), [
            'form' => 'batch_capacity',
            'action' => 'set_capacity',
            'room_ids' => [(string) $room1->id],
            'capacity' => 0,
        ])
        ->assertRedirect(route('admin.rooms.index'))
        ->assertSessionHasErrors('capacity');

    $this->actingAs($this->admin)
        ->get(route('admin.rooms.index'))
        ->assertOk()
        ->assertSee('\u0022selectedIds\u0022:['.$room1->id.']', false);
});

test('impor dosen menolak NIP tidak 18 digit atau notasi ilmiah serta menampilkan copy toast akurat', function () {
    $invalidScientificCsv = "Nama,NIP,Homebase\n\"Dosen Ilmiah\",1.98501E+17,PTIK\n";

    $this->actingAs($this->admin)
        ->from(route('admin.lecturers.index'))
        ->post(route('admin.lecturers.import'), [
            'form' => 'import',
            'file' => UploadedFile::fake()->createWithContent('invalid-nip.csv', $invalidScientificCsv),
        ])
        ->assertRedirect(route('admin.lecturers.index'))
        ->assertSessionHas('error')
        ->assertSessionHas('error_code', 'LECTURER_IMPORT_INVALID_NIP');

    // DomainException pada modal impor harus menandai data-validation-errors="true" agar modal tidak tertutup paksa
    $this->actingAs($this->admin)
        ->get(route('admin.lecturers.index'))
        ->assertOk()
        ->assertSee('data-validation-errors="true"', false)
        ->assertSee('harus terdiri atas 18 angka', false);

    expect(Lecturer::query()->where('name', 'Dosen Ilmiah')->exists())->toBeFalse();

    $invalidNidnCsv = "Nama,NIDN\n\"Dosen NIDN Panjang\",123456789012345678901\n";

    $this->actingAs($this->admin)
        ->from(route('admin.lecturers.index'))
        ->post(route('admin.lecturers.import'), [
            'form' => 'import',
            'file' => UploadedFile::fake()->createWithContent('invalid-nidn.csv', $invalidNidnCsv),
        ])
        ->assertRedirect(route('admin.lecturers.index'))
        ->assertSessionHas('error_code', 'LECTURER_IMPORT_INVALID_NIDN');

    $validCsv = "Nama,NIP\n\"Dosen Valid NIP\",198501012015041001\n";

    $this->actingAs($this->admin)
        ->post(route('admin.lecturers.import'), [
            'form' => 'import',
            'file' => UploadedFile::fake()->createWithContent('valid-nip.csv', $validCsv),
        ])
        ->assertSessionHas('toast.message', 'Dosen tanpa NIP dan NIDN tetap berstatus Perlu verifikasi.');
});

test('target SKS tanpa periode aktif ditolak secara eksplisit di simpan tunggal, edit massal, dan batch', function () {
    $lecturer = Lecturer::factory()->create(['name' => 'Dr. Tanpa Periode']);

    // Tidak ada periode aktif -> simpan profil tanpa SKS tetap berhasil
    $this->actingAs($this->admin)
        ->put(route('admin.lecturers.update', $lecturer), [
            'form' => 'lecturer',
            'name' => 'Dr. Tanpa Periode Updated',
            'profile_status' => LecturerProfileStatus::Verified->value,
        ])
        ->assertSessionHasNoErrors()
        ->assertSessionMissing('error');

    // Mengisi target_sks tanpa periode aktif ditolak dengan DomainException
    $this->actingAs($this->admin)
        ->from(route('admin.lecturers.index'))
        ->put(route('admin.lecturers.update', $lecturer), [
            'form' => 'lecturer',
            'name' => 'Dr. Tanpa Periode Updated',
            'profile_status' => LecturerProfileStatus::Verified->value,
            'target_sks' => 12,
            'max_sks' => 16,
        ])
        ->assertRedirect(route('admin.lecturers.index'))
        ->assertSessionHas('error_code', 'DATA_INCOMPLETE');

    // Bulk update mengisi target_sks tanpa periode aktif juga ditolak
    $this->actingAs($this->admin)
        ->from(route('admin.lecturers.index'))
        ->put(route('admin.lecturers.bulk-update'), [
            'form' => 'bulk_lecturers',
            'lecturers' => [
                [
                    'id' => $lecturer->id,
                    'name' => 'Dr. Tanpa Periode Updated',
                    'profile_status' => LecturerProfileStatus::Verified->value,
                    'target_sks' => 12,
                    'max_sks' => 16,
                ],
            ],
        ])
        ->assertRedirect(route('admin.lecturers.index'))
        ->assertSessionHas('error_code', 'DATA_INCOMPLETE');

    // Batch set_target_sks tanpa periode aktif -> gagal dengan data-validation-errors="true" & selectedIds terjaga
    $this->actingAs($this->admin)
        ->from(route('admin.lecturers.index'))
        ->post(route('admin.lecturers.batch'), [
            'form' => 'batch_target',
            'action' => 'set_target_sks',
            'lecturer_ids' => [$lecturer->id],
            'target_sks' => 12,
            'max_sks' => 16,
        ])
        ->assertRedirect(route('admin.lecturers.index'))
        ->assertSessionHas('error_code', 'DATA_INCOMPLETE');

    $this->actingAs($this->admin)
        ->get(route('admin.lecturers.index'))
        ->assertOk()
        ->assertSee('data-validation-errors="true"', false)
        ->assertSee('Belum ada semester aktif untuk menyimpan target SKS.');
});

test('BatchLecturerRequest menolak SKS desimal atau kosong serta tampilan SKS parsial menampilkan tanda pisah', function () {
    $period = Period::factory()->create(['is_active' => true]);
    $lecturer = Lecturer::factory()->create(['name' => 'Dr. Parsial SKS']);

    // Desimal ditolak
    $this->actingAs($this->admin)
        ->from(route('admin.lecturers.index'))
        ->post(route('admin.lecturers.batch'), [
            'form' => 'batch_target',
            'action' => 'set_target_sks',
            'lecturer_ids' => [$lecturer->id],
            'target_sks' => '12.5',
            'max_sks' => '16',
        ])
        ->assertSessionHasErrors('target_sks');

    // Kosong ditolak saat set_target_sks
    $this->actingAs($this->admin)
        ->from(route('admin.lecturers.index'))
        ->post(route('admin.lecturers.batch'), [
            'form' => 'batch_target',
            'action' => 'set_target_sks',
            'lecturer_ids' => [$lecturer->id],
        ])
        ->assertSessionHasErrors(['target_sks', 'max_sks']);

    // Partial NULL (hanya target_sks terisi, max_sks null) tidak mengarang "maks 16 SKS"
    LecturerLoadTarget::create([
        'lecturer_id' => $lecturer->id,
        'period_id' => $period->id,
        'target_sks' => 10,
        'max_sks' => null,
    ]);

    $this->actingAs($this->admin)
        ->get(route('admin.lecturers.index'))
        ->assertOk()
        ->assertSee('10 SKS')
        ->assertSee('/ maks —')
        ->assertDontSee('/ maks 16 SKS');
});

test('masa jabatan pimpinan menolak valid_to lampau tanpa valid_from, tidak menggandakan akhir hari ini, menghitung remove_leadership akurat, dan mengekspor pimpinan terjadwal', function () {
    $leader = Lecturer::factory()->create(['name' => 'Dr. Pimpinan Satu']);
    $nonLeader = Lecturer::factory()->create(['name' => 'Dr. Bukan Pimpinan']);

    // leadership_from kosong + leadership_to kemarin ditolak (tidak tersimpan valid_from > valid_to)
    $this->actingAs($this->admin)
        ->from(route('admin.lecturers.index'))
        ->put(route('admin.lecturers.update', $leader), [
            'form' => 'lecturer',
            'name' => $leader->name,
            'profile_status' => LecturerProfileStatus::Verified->value,
            'is_leader' => '1',
            'leadership_position' => 'Ketua Jurusan',
            'leadership_from' => '',
            'leadership_to' => '2026-11-03',
        ])
        ->assertSessionHasErrors('leadership_to');

    expect(LeadershipTerm::query()->whereBelongsTo($leader)->exists())->toBeFalse();

    // Jabatan yang berakhir HARI INI tidak boleh muncul di leadership_history
    LeadershipTerm::create([
        'lecturer_id' => $leader->id,
        'position' => 'Kaprodi PTIK',
        'valid_from' => '2026-01-01',
        'valid_to' => '2026-11-04',
    ]);

    $this->actingAs($this->admin)
        ->get(route('admin.lecturers.index'))
        ->assertOk()
        ->assertSee('\u0022leadership_history\u0022:[]', false);

    // Batch remove_leadership pada 1 pimpinan + 1 non-pimpinan menghitung 1 (bukan 2)
    $this->actingAs($this->admin)
        ->post(route('admin.lecturers.batch'), [
            'action' => 'remove_leadership',
            'lecturer_ids' => [$leader->id, $nonLeader->id],
        ])
        ->assertSessionHas('toast.type', 'success')
        ->assertSessionHas('toast.title', 'Status pimpinan dicabut dari 1 dosen');

    // Batch remove_leadership ulang saat 0 pimpinan memberi info toast
    $this->actingAs($this->admin)
        ->post(route('admin.lecturers.batch'), [
            'action' => 'remove_leadership',
            'lecturer_ids' => [$leader->id, $nonLeader->id],
        ])
        ->assertSessionHas('toast.type', 'info');

    // Pimpinan terjadwal (masa depan) ikut muncul di ekspor CSV filter=pimpinan
    LeadershipTerm::create([
        'lecturer_id' => $leader->id,
        'position' => 'Sekretaris Jurusan',
        'valid_from' => '2026-12-01',
        'valid_to' => null,
    ]);

    $csvResponse = $this->actingAs($this->admin)
        ->get(route('admin.lecturers.export', ['filter' => 'pimpinan']))
        ->assertOk();

    expect($csvResponse->streamedContent())->toContain('Terjadwal: Sekretaris Jurusan');
});
