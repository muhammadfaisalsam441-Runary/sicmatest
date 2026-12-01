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
        Schema::create('room_checkins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_block_id')->nullable()->constrained('room_blocks')->nullOnDelete();
            $table->string('source_type', 20);
            $table->foreignId('reservation_id')->nullable()->constrained('reservations')->cascadeOnDelete();
            $table->foreignId('schedule_session_id')->nullable()->constrained('schedule_sessions')->nullOnDelete();
            $table->date('occurrence_date');
            $table->foreignId('room_id')->constrained('rooms')->cascadeOnDelete();
            $table->foreignId('class_group_id')->nullable()->constrained('class_groups')->nullOnDelete();
            $table->foreignId('submitted_by')->constrained('users')->cascadeOnDelete();
            $table->string('photo_path', 255);
            $table->string('photo_mime', 50);
            $table->unsignedInteger('photo_size_bytes');
            $table->string('note', 255)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->unsignedSmallInteger('accuracy_meters')->nullable();
            $table->string('location_status', 24)->default('not_collected');
            $table->string('verification_status', 24)->default('submitted');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 255)->nullable();
            $table->timestamp('checked_in_at');
            $table->timestamps();

            $table->index(['occurrence_date', 'room_id']);
            $table->index(['source_type', 'occurrence_date']);
            $table->index(['room_block_id']);
            $table->index(['verification_status', 'occurrence_date']);
            $table->unique(['reservation_id']);
            $table->unique(['schedule_session_id', 'occurrence_date', 'room_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('room_checkins');
    }
};
