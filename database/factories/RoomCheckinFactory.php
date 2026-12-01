<?php

namespace Database\Factories;

use App\Enums\CheckinVerificationStatus;
use App\Models\Academic\ClassGroup;
use App\Models\Reservation\Reservation;
use App\Models\Room\Room;
use App\Models\Room\RoomCheckin;
use App\Models\Scheduling\ScheduleSession;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<RoomCheckin>
 */
class RoomCheckinFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     *
     * @var class-string<RoomCheckin>
     */
    protected $model = RoomCheckin::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'room_block_id' => null,
            'source_type' => 'reservation',
            'reservation_id' => Reservation::factory(),
            'schedule_session_id' => null,
            'occurrence_date' => now()->toDateString(),
            'room_id' => Room::factory(),
            'class_group_id' => ClassGroup::factory(),
            'submitted_by' => User::factory(),
            'photo_path' => 'checkins/'.now()->format('Y/m').'/'.Str::uuid().'.jpg',
            'photo_mime' => 'image/jpeg',
            'photo_size_bytes' => 102400,
            'note' => null,
            'latitude' => null,
            'longitude' => null,
            'accuracy_meters' => null,
            'location_status' => 'not_collected',
            'verification_status' => CheckinVerificationStatus::Submitted,
            'reviewed_by' => null,
            'reviewed_at' => null,
            'review_note' => null,
            'checked_in_at' => now(),
        ];
    }

    /**
     * Check-in yang sudah diverifikasi admin.
     */
    public function verified(?User $admin = null): static
    {
        return $this->state(fn (array $attributes): array => [
            'verification_status' => CheckinVerificationStatus::Verified,
            'reviewed_by' => $admin?->id ?? User::factory()->admin(),
            'reviewed_at' => now(),
        ]);
    }

    /**
     * Check-in yang ditandai bermasalah oleh admin.
     */
    public function flagged(string $note = 'Foto ruang tidak sesuai', ?User $admin = null): static
    {
        return $this->state(fn (array $attributes): array => [
            'verification_status' => CheckinVerificationStatus::Flagged,
            'reviewed_by' => $admin?->id ?? User::factory()->admin(),
            'reviewed_at' => now(),
            'review_note' => $note,
        ]);
    }

    /**
     * Check-in untuk perkuliahan terjadwal.
     */
    public function forSchedule(ScheduleSession $session): static
    {
        return $this->state(fn (array $attributes): array => [
            'source_type' => 'schedule',
            'reservation_id' => null,
            'schedule_session_id' => $session->id,
            'room_id' => $session->room_id,
        ]);
    }
}
