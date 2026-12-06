<?php

/*
|--------------------------------------------------------------------------
| Konfigurasi SICMA
|--------------------------------------------------------------------------
|
| Kebijakan operasional SICMA. Nilai bertanda "BELUM DITETAPKAN" adalah
| nilai sementara untuk pengembangan dan wajib dikonfirmasi jurusan
| (keputusan K01–K09 di SICMA_Workflow_AI_Agent.md Bagian 11) sebelum
| dipakai sungguhan. Jangan mengubahnya menjadi kebijakan tanpa persetujuan.
|
*/

return [

    'timezone' => 'Asia/Makassar',

    'timezone_label' => 'WITA',

    'operating_hours' => [
        'start' => '07:30',
        'end' => '17:30',
    ],

    'reservation' => [
        'default_minutes' => 100,
        'min_minutes' => 30, // BELUM DITETAPKAN
        'max_minutes' => 200, // 4 SKS = 200 menit
        'duration_options' => [
            30 => '30 menit',
            50 => '1 SKS (50 menit)',
            100 => '2 SKS (100 menit)',
            150 => '3 SKS (150 menit)',
            200 => '4 SKS (200 menit)',
        ],
        // Pilihan "Kegiatan" saat memesan ruang (sesuai desain Pesan ruang).
        // "Kuliah Pengganti" tidak dipesan di sini: pertemuan kuliah dipindah lewat My Class → Pindahkan.
        'purposes' => ['Diskusi / Kerja Kelompok', 'Praktikum Tambahan', 'Seminar / Ujian', 'Kegiatan Organisasi / Himpunan', 'Lainnya'],
        // Tetap memuat "Kuliah Pengganti" agar reservasi pengganti dan data lama mengikuti aturan hari kuliah.
        'academic_purposes' => ['Kuliah Pengganti', 'Praktikum Tambahan'],
        'max_days_ahead' => 7, // BELUM DITETAPKAN
        'max_active_per_class' => 3, // BELUM DITETAPKAN
        'checkin_open_minutes_before' => 15, // BELUM DITETAPKAN
        'checkin_grace_minutes' => 15, // BELUM DITETAPKAN
        'auto_expire_no_show' => false, // BELUM DITETAPKAN
        'extend_minutes' => 30, // desain: "+30 menit"
    ],

    'checkin' => [
        'require_photo_for_reservation' => true,
        'max_photo_kb' => 5120,
        'schedule_open_minutes_before' => 15,
        'schedule_grace_minutes' => 15,
        'retention_days' => 60,
    ],

    'privacy' => [
        // Keterlihatan nama pemesan kelas lain di Aktivitas Portal Keti. BELUM DITETAPKAN (keputusan K).
        'show_booker_name_to_keti' => false,
    ],

    // Pilihan "Lapor kendala" di halaman penggunaan aktif.
    'facility_issues' => ['AC tidak dingin', 'Proyektor tidak menyala', 'Stopkontak tidak berfungsi', 'Kursi atau meja kurang', 'Ruang kotor', 'Lainnya'],

    'verification' => [
        'code_ttl_minutes' => 15,
        'max_attempts' => 5,
        'resend_cooldown_seconds' => 60,
    ],

    'keti' => [
        'max_per_class' => 2,
    ],

    'public_portal' => [
        'cache_seconds' => 60,
        // Label di dekat status ruang. Desain memakai "Data simulasi"; ganti lewat .env saat memakai jadwal resmi,
        // mis. SICMA_DATA_LABEL="Jadwal resmi", atau sembunyikan dengan SICMA_SHOW_DATA_LABEL=false.
        'show_sim_label' => (bool) env('SICMA_SHOW_DATA_LABEL', true),
        'sim_label' => env('SICMA_DATA_LABEL', 'Data simulasi'),
    ],

    'scheduler' => [
        'time_limits' => [
            'cepat' => 15,
            'seimbang' => 60,
            'mendalam' => 180,
        ],
        'fuzzy_enabled' => false, // BELUM DISAHKAN
        // Kapasitas ruang kurang dari jumlah peserta: masalah wajib (true) atau peringatan (false). BELUM DITETAPKAN
        'capacity_blocks_publish' => false,
        'run_mode' => env('SICMA_SCHEDULER_MODE', 'queue'),
        'grace_seconds' => 30,
        'queue_wait_seconds' => 600,
        'days' => [1, 2, 3, 4, 5], // Perkuliahan hanya Senin–Jumat.
        'friday_break' => [
            'start' => 720, // 12:00 WITA
            'end' => 790,   // 13:10 WITA
        ],
        'max_sessions_per_class_per_day' => 3,
        'ideal_sessions_per_class_per_day' => 2,
    ],

    'polling_seconds' => 30,

    'realtime' => [
        'enabled' => (bool) env('SICMA_REALTIME_ENABLED', true),
        'channel' => env('SICMA_REALTIME_CHANNEL', 'sicma.availability'),
        'event' => 'availability.updated',
    ],

];
