<?php

namespace Tests\Feature;

use App\Enums\CheckinVerificationStatus;
use App\Models\Academic\ClassGroup;
use App\Models\Room\Room;
use App\Models\Room\RoomCheckin;
use App\Models\User\User;
use App\Services\Room\CheckinPhotoProcessor;
use App\Services\Room\ReservationService;
use App\Services\Room\RoomCheckinService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CheckinPhotoCompressionTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_processor_converts_jpeg_to_webp_with_valid_magic_bytes_and_smaller_size(): void
    {
        Storage::fake('local');

        $rawBytes = $this->makeNoisyJpeg(1600, 1200, 100);
        $upload = UploadedFile::fake()->createWithContent('camera.jpg', $rawBytes);

        $result = app(CheckinPhotoProcessor::class)->store($upload, 'checkins/2026/12', 'local');

        $this->assertStringStartsWith('checkins/2026/12/', $result['path']);
        $this->assertStringEndsWith('.webp', $result['path']);
        $this->assertSame('image/webp', $result['mime']);
        $this->assertGreaterThan(0, $result['size']);
        $this->assertLessThan(strlen($rawBytes), $result['size']);

        Storage::disk('local')->assertExists($result['path']);
        $storedBytes = Storage::disk('local')->get($result['path']);

        $this->assertSame($result['size'], strlen($storedBytes));
        $this->assertSame('RIFF', substr($storedBytes, 0, 4));
        $this->assertSame('WEBP', substr($storedBytes, 8, 4));

        $info = getimagesizefromstring($storedBytes);
        $this->assertIsArray($info);
        $this->assertSame(1280, $info[0]);
        $this->assertSame(960, $info[1]);
        $this->assertSame('image/webp', $info['mime']);
    }

    public function test_processor_converts_transparent_png_to_webp_preserving_alpha(): void
    {
        Storage::fake('local');

        $image = imagecreatetruecolor(200, 100);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
        imagefill($image, 0, 0, $transparent);
        $opaqueBlue = imagecolorallocatealpha($image, 20, 90, 200, 0);
        imagefilledrectangle($image, 50, 20, 150, 80, $opaqueBlue);

        ob_start();
        imagepng($image);
        $pngBytes = (string) ob_get_clean();
        imagedestroy($image);

        $upload = UploadedFile::fake()->createWithContent('diagram.png', $pngBytes);
        $result = app(CheckinPhotoProcessor::class)->store($upload, 'checkins/2026/12', 'local');

        $this->assertStringEndsWith('.webp', $result['path']);
        $this->assertSame('image/webp', $result['mime']);

        $storedBytes = Storage::disk('local')->get($result['path']);
        $decoded = imagecreatefromwebp('data://image/webp;base64,'.base64_encode($storedBytes));
        $this->assertNotFalse($decoded);

        $cornerColor = imagecolorsforindex($decoded, imagecolorat($decoded, 5, 5));
        $centerColor = imagecolorsforindex($decoded, imagecolorat($decoded, 100, 50));
        imagedestroy($decoded);

        $this->assertGreaterThanOrEqual(120, $cornerColor['alpha']);
        $this->assertSame(0, $centerColor['alpha']);
    }

    public function test_processor_resizes_oversized_portrait_and_does_not_upscale_small_images(): void
    {
        Storage::fake('local');
        $processor = app(CheckinPhotoProcessor::class);

        $portraitBytes = $this->makeNoisyJpeg(1500, 3000, 85);
        $portraitResult = $processor->store(
            UploadedFile::fake()->createWithContent('portrait.jpg', $portraitBytes),
            'checkins/2026/12',
            'local',
        );

        $portraitInfo = getimagesizefromstring(Storage::disk('local')->get($portraitResult['path']));
        $this->assertIsArray($portraitInfo);
        $this->assertSame(640, $portraitInfo[0]);
        $this->assertSame(1280, $portraitInfo[1]);

        $smallBytes = $this->makeNoisyJpeg(400, 300, 85);
        $smallResult = $processor->store(
            UploadedFile::fake()->createWithContent('small.jpg', $smallBytes),
            'checkins/2026/12',
            'local',
        );

        $smallInfo = getimagesizefromstring(Storage::disk('local')->get($smallResult['path']));
        $this->assertIsArray($smallInfo);
        $this->assertSame(400, $smallInfo[0]);
        $this->assertSame(300, $smallInfo[1]);
    }

    public function test_processor_normalizes_jpeg_exif_orientation_and_strips_exif_metadata(): void
    {
        if (! function_exists('exif_read_data')) {
            $this->markTestSkipped('Ekstensi exif tidak aktif.');
        }

        Storage::fake('local');

        $rawJpeg = $this->makeNoisyJpeg(320, 160, 85);
        $tiffHeader = "\x49\x49\x2A\x00\x08\x00\x00\x00"
            ."\x01\x00"
            ."\x12\x01\x03\x00\x01\x00\x00\x00\x06\x00\x00\x00"
            ."\x00\x00\x00\x00";
        $app1 = "\xFF\xE1".pack('n', 2 + 6 + strlen($tiffHeader))."Exif\x00\x00".$tiffHeader;
        $exifJpeg = "\xFF\xD8".$app1.substr($rawJpeg, 2);

        $upload = UploadedFile::fake()->createWithContent('rotated.jpg', $exifJpeg);
        $result = app(CheckinPhotoProcessor::class)->store($upload, 'checkins/2026/12', 'local');

        $storedBytes = Storage::disk('local')->get($result['path']);
        $info = getimagesizefromstring($storedBytes);

        $this->assertIsArray($info);
        $this->assertSame(160, $info[0]);
        $this->assertSame(320, $info[1]);
        $this->assertStringNotContainsString('Exif', $storedBytes);
    }

    public function test_processor_reencodes_webp_and_falls_back_cleanly_for_undecodable_files(): void
    {
        Storage::fake('local');
        $processor = app(CheckinPhotoProcessor::class);

        $image = imagecreatetruecolor(800, 600);
        $fill = imagecolorallocate($image, 30, 120, 80);
        imagefilledrectangle($image, 0, 0, 799, 599, $fill);
        ob_start();
        imagewebp($image, null, 95);
        $webpBytes = (string) ob_get_clean();
        imagedestroy($image);

        $webpResult = $processor->store(
            UploadedFile::fake()->createWithContent('already.webp', $webpBytes),
            'checkins/2026/12',
            'local',
        );

        $this->assertStringEndsWith('.webp', $webpResult['path']);
        $this->assertSame('image/webp', $webpResult['mime']);
        Storage::disk('local')->assertExists($webpResult['path']);

        $fallbackUpload = UploadedFile::fake()->createWithContent('corrupt.jpg', 'not-a-valid-image-payload');
        $fallbackResult = $processor->store($fallbackUpload, 'checkins/2026/12', 'local');

        $this->assertStringStartsWith('checkins/2026/12/', $fallbackResult['path']);
        $this->assertSame(strlen('not-a-valid-image-payload'), $fallbackResult['size']);
        Storage::disk('local')->assertExists($fallbackResult['path']);
    }

    public function test_http_checkin_uploads_store_compressed_webp_photos(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-04 10:00'));
        officialVersion();
        Storage::fake('local');

        $classGroup = ClassGroup::factory()->create(['name' => 'Tekom A']);
        $keti = User::factory()->approvedKeti($classGroup)->create();
        $roomReservation = Room::factory()->create(['name' => 'AE 105']);
        $roomSchedule = Room::factory()->create(['name' => 'AE 106']);

        $reservation = app(ReservationService::class)->create(
            $keti,
            $roomReservation,
            now(),
            now()->addHour(),
            'Diskusi WebP',
            15,
            (string) str()->uuid(),
        );

        $jpegBytes = $this->makeNoisyJpeg(1800, 1200, 95);

        $this->actingAs($keti)
            ->post(route('keti.reservations.start', $reservation), [
                'photo' => UploadedFile::fake()->createWithContent('bukti-reservasi.jpg', $jpegBytes),
                'note' => 'Check-in reservasi',
            ])
            ->assertRedirect(route('keti.reservations.show', $reservation))
            ->assertSessionHasNoErrors();

        $reservationCheckin = RoomCheckin::query()->where('reservation_id', $reservation->id)->sole();

        $this->assertSame('image/webp', $reservationCheckin->photo_mime);
        $this->assertStringEndsWith('.webp', $reservationCheckin->photo_path);
        $this->assertLessThan(strlen($jpegBytes), $reservationCheckin->photo_size_bytes);
        Storage::disk('local')->assertExists($reservationCheckin->photo_path);

        $session = meetingSession(
            [$classGroup],
            [
                'title' => 'Pemrograman Web',
                'day_of_week' => 3,
                'start_minute' => 600,
                'end_minute' => 700,
                'room_id' => $roomSchedule->id,
            ],
        );

        $pngImage = imagecreatetruecolor(1400, 700);
        $bg = imagecolorallocate($pngImage, 15, 60, 140);
        imagefilledrectangle($pngImage, 0, 0, 1399, 699, $bg);
        ob_start();
        imagepng($pngImage);
        $pngBytes = (string) ob_get_clean();
        imagedestroy($pngImage);

        $this->actingAs($keti)
            ->post(route('keti.my-class.checkin'), [
                'session_id' => $session->id,
                'original_date' => '2026-11-04',
                'photo' => UploadedFile::fake()->createWithContent('bukti-kuliah.png', $pngBytes),
                'note' => 'Check-in jadwal',
            ])
            ->assertSessionHasNoErrors();

        $scheduleCheckin = RoomCheckin::query()->where('schedule_session_id', $session->id)->sole();

        $this->assertSame('image/webp', $scheduleCheckin->photo_mime);
        $this->assertStringEndsWith('.webp', $scheduleCheckin->photo_path);
        Storage::disk('local')->assertExists($scheduleCheckin->photo_path);

        $storedScheduleInfo = getimagesizefromstring(Storage::disk('local')->get($scheduleCheckin->photo_path));
        $this->assertIsArray($storedScheduleInfo);
        $this->assertSame(1280, $storedScheduleInfo[0]);
        $this->assertSame(640, $storedScheduleInfo[1]);

        $admin = User::factory()->admin()->create();
        app(RoomCheckinService::class)->review(
            $reservationCheckin,
            $admin,
            CheckinVerificationStatus::Flagged,
            'Foto kurang jelas',
        );

        $oldReservationPath = $reservationCheckin->photo_path;

        $this->actingAs($keti)
            ->post(route('keti.reservations.checkin', $reservation), [
                'photo' => UploadedFile::fake()->createWithContent('reupload.jpg', $this->makeNoisyJpeg(1600, 900, 90)),
                'note' => 'Foto pengganti lebih jelas',
            ])
            ->assertRedirect(route('keti.reservations.show', $reservation))
            ->assertSessionHasNoErrors();

        $updatedReservationCheckin = $reservationCheckin->fresh();
        $this->assertSame('image/webp', $updatedReservationCheckin->photo_mime);
        $this->assertStringEndsWith('.webp', $updatedReservationCheckin->photo_path);
        $this->assertNotSame($oldReservationPath, $updatedReservationCheckin->photo_path);
        Storage::disk('local')->assertMissing($oldReservationPath);
        Storage::disk('local')->assertExists($updatedReservationCheckin->photo_path);
    }

    public function test_http_checkin_rejects_unsupported_mime_and_oversized_photo(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-04 10:00'));
        officialVersion();
        Storage::fake('local');

        $classGroup = ClassGroup::factory()->create(['name' => 'Tekom B']);
        $keti = User::factory()->approvedKeti($classGroup)->create();
        $room = Room::factory()->create(['name' => 'AE 108']);

        $reservation = app(ReservationService::class)->create(
            $keti,
            $room,
            now(),
            now()->addHour(),
            'Uji validasi foto',
            10,
            (string) str()->uuid(),
        );

        $this->actingAs($keti)
            ->from(route('keti.reservations.show', $reservation))
            ->post(route('keti.reservations.start', $reservation), [
                'photo' => UploadedFile::fake()->create('dokumen.pdf', 200, 'application/pdf'),
            ])
            ->assertRedirect(route('keti.reservations.show', $reservation))
            ->assertSessionHasErrors('photo');

        $oversizedKb = (int) config('sicma.checkin.max_photo_kb', 5120) + 100;

        $this->actingAs($keti)
            ->from(route('keti.reservations.show', $reservation))
            ->post(route('keti.reservations.start', $reservation), [
                'photo' => UploadedFile::fake()->create('terlalu-besar.jpg', $oversizedKb, 'image/jpeg'),
            ])
            ->assertRedirect(route('keti.reservations.show', $reservation))
            ->assertSessionHasErrors('photo');
    }

    private function makeNoisyJpeg(int $width, int $height, int $quality): string
    {
        $image = imagecreatetruecolor($width, $height);
        $bg = imagecolorallocate($image, 210, 220, 235);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, $bg);

        for ($i = 0; $i < 40; $i++) {
            $color = imagecolorallocate($image, ($i * 37) % 255, ($i * 73) % 255, ($i * 19) % 255);
            imagefilledrectangle(
                $image,
                ($i * 29) % $width,
                ($i * 43) % $height,
                min($width - 1, (($i * 29) % $width) + 120),
                min($height - 1, (($i * 43) % $height) + 90),
                $color,
            );
        }

        ob_start();
        imagejpeg($image, null, $quality);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }
}
