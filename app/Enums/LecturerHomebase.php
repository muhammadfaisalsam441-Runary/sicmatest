<?php

namespace App\Enums;

/**
 * Homebase dosen.
 */
enum LecturerHomebase: string
{
    case Ptik = 'ptik';
    case Tekom = 'tekom';
    case External = 'external';

    /**
     * Label berbahasa Indonesia untuk antarmuka.
     */
    public function label(): string
    {
        return match ($this) {
            self::Ptik => 'Homebase PTIK',
            self::Tekom => 'Homebase Teknik Komputer',
            self::External => 'Luar JTIK',
        };
    }

    /**
     * Label ringkas untuk lencana tabel.
     */
    public function shortLabel(): string
    {
        return match ($this) {
            self::Ptik => 'PTIK',
            self::Tekom => 'Teknik Komputer',
            self::External => 'Luar JTIK',
        };
    }
}
