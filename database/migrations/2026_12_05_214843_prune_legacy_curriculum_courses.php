<?php

use App\Models\Academic\Course;
use Database\Seeders\GenapCourseCatalogSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (app()->runningUnitTests() || ! Course::query()->exists()) {
            return;
        }

        GenapCourseCatalogSeeder::pruneLegacyCourses();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Penjadwalan ulang kurikulum lama dikelola lewat daftar mata kuliah aktif.
    }
};
