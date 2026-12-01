<?php

namespace App\Models\Room;

use App\Enums\CheckinVerificationStatus;
use App\Models\Academic\ClassGroup;
use App\Models\Reservation\Reservation;
use App\Models\Scheduling\ScheduleSession;
use App\Models\User\User;
use Database\Factories\RoomCheckinFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Bukti foto check-in penggunaan ruang (dari reservasi maupun perkuliahan terjadwal).
 */
#[Fillable([
    'room_block_id',
    'source_type',
    'reservation_id',
    'schedule_session_id',
    'occurrence_date',
    'room_id',
    'class_group_id',
    'submitted_by',
    'photo_path',
    'photo_mime',
    'photo_size_bytes',
    'note',
    'latitude',
    'longitude',
    'accuracy_meters',
    'location_status',
    'verification_status',
    'reviewed_by',
    'reviewed_at',
    'review_note',
    'checked_in_at',
])]
class RoomCheckin extends Model
{
    /** @use HasFactory<RoomCheckinFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'occurrence_date' => 'date',
            'photo_size_bytes' => 'integer',
            'latitude' => 'float',
            'longitude' => 'float',
            'accuracy_meters' => 'integer',
            'verification_status' => CheckinVerificationStatus::class,
            'reviewed_at' => 'datetime',
            'checked_in_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<RoomBlock, $this>
     */
    public function roomBlock(): BelongsTo
    {
        return $this->belongsTo(RoomBlock::class);
    }

    /**
     * @return BelongsTo<Reservation, $this>
     */
    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    /**
     * @return BelongsTo<ScheduleSession, $this>
     */
    public function scheduleSession(): BelongsTo
    {
        return $this->belongsTo(ScheduleSession::class);
    }

    /**
     * @return BelongsTo<Room, $this>
     */
    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class)->withTrashed();
    }

    /**
     * @return BelongsTo<ClassGroup, $this>
     */
    public function classGroup(): BelongsTo
    {
        return $this->belongsTo(ClassGroup::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
