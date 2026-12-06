<?php

use App\Models\Academic\Course;
use App\Models\Lecturer\Lecturer;
use Database\Seeders\LecturerExpertiseSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        if (app()->runningUnitTests() || ! Course::query()->exists() || ! Lecturer::query()->exists()) {
            return;
        }

        (new LecturerExpertiseSeeder)->run();
    }

    public function down(): void
    {
        // Tidak ada rollback otomatis untuk menjaga keahlian dosen yang sudah disunting admin.
    }
};
