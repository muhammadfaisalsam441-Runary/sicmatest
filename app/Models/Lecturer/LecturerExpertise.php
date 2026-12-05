<?php

namespace App\Models\Lecturer;

use App\Models\Academic\Course;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Bukti keahlian dosen (per mata kuliah atau bidang).
 */
#[Fillable(['lecturer_id', 'course_id', 'field', 'verified_at'])]
class LecturerExpertise extends Model
{
    public const ADMIN_TEACHING = 'penugasan_admin';

    public const ADMIN_EXCLUDED = 'pengecualian_admin';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'verified_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Lecturer, $this>
     */
    public function lecturer(): BelongsTo
    {
        return $this->belongsTo(Lecturer::class);
    }

    /**
     * @return BelongsTo<Course, $this>
     */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class)->withTrashed();
    }
}
