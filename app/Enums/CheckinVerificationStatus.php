<?php

namespace App\Enums;

/**
 * Status verifikasi bukti foto check-in ruangan.
 */
enum CheckinVerificationStatus: string
{
    case Submitted = 'submitted';
    case Verified = 'verified';
    case Flagged = 'flagged';

    /**
     * Label berbahasa Indonesia untuk antarmuka.
     */
    public function label(): string
    {
        return match ($this) {
            self::Submitted => 'Menunggu tinjauan',
            self::Verified => 'Terverifikasi',
            self::Flagged => 'Ditandai',
        };
    }

    /**
     * Varian badge di UI: Menunggu tinjauan (biru), Terverifikasi (hijau), Ditandai (merah).
     */
    public function badgeVariant(): string
    {
        return match ($this) {
            self::Submitted => 'primary',
            self::Verified => 'success',
            self::Flagged => 'danger',
        };
    }
}
