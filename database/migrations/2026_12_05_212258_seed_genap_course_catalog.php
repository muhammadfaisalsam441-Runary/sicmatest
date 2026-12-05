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

        (new GenapCourseCatalogSeeder)->run();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Master mata kuliah tetap dipertahankan agar tidak memutus referensi penawaran yang sudah ada.
    }
};
