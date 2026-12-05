<?php

use App\Models\Academic\Course;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table): void {
            $table->string('study_program', 120)->nullable()->after('curriculum');
            $table->unsignedTinyInteger('semester')->nullable()->after('study_program');
            $table->string('track', 30)->nullable()->after('semester');
            $table->index(['study_program', 'semester', 'track'], 'courses_package_index');
        });

        Course::backfillCurriculumMetadata();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('courses', function (Blueprint $table): void {
            $table->dropIndex('courses_package_index');
            $table->dropColumn(['study_program', 'semester', 'track']);
        });
    }
};
