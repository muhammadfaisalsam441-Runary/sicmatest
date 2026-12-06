<?php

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
        Schema::table('room_blocks', function (Blueprint $table): void {
            $table->timestamp('released_at')->nullable()->after('is_active');
            $table->foreignId('released_by')->nullable()->after('released_at')->constrained('users')->nullOnDelete();
            $table->string('release_reason', 255)->nullable()->after('released_by');

            $table->index(['source_type', 'released_at', 'start_at'], 'room_blocks_source_released_start_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('room_blocks', function (Blueprint $table): void {
            $table->dropIndex('room_blocks_source_released_start_idx');
            $table->dropConstrainedForeignId('released_by');
            $table->dropColumn(['released_at', 'release_reason']);
        });
    }
};
