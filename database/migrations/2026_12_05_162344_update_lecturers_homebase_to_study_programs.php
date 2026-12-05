<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('lecturers', function (Blueprint $table): void {
            $table->string('homebase', 30)->nullable()->change();
        });

        DB::table('lecturers')
            ->where('homebase', 'jtik')
            ->update(['homebase' => null]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('lecturers')
            ->whereIn('homebase', ['ptik', 'tekom'])
            ->update(['homebase' => 'jtik']);

        Schema::table('lecturers', function (Blueprint $table): void {
            $table->enum('homebase', ['jtik', 'external'])->nullable()->change();
        });
    }
};
