<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * When each trainer works (ADR 0054): windows of a weekday (1 is Monday,
     * 7 is Sunday) at a branch, from and until a time on the same day in the
     * gym's time zone, several a day if needed; and days off, one day or a
     * range, with an optional reason. A trainer without hours can be booked
     * whenever the branch is open.
     */
    public function up(): void
    {
        Schema::create('trainer_hours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('trainer_staff_id');
            $table->foreignId('branch_id');
            $table->smallInteger('weekday');
            $table->time('starts_at');
            $table->time('ends_at');
            $table->timestampsTz();

            $table->index(['organization_id', 'trainer_staff_id', 'weekday']);

            $table->foreign(['organization_id', 'trainer_staff_id'])->references(['organization_id', 'id'])->on('staff')->cascadeOnDelete();
            $table->foreign(['organization_id', 'branch_id'])->references(['organization_id', 'id'])->on('branches')->cascadeOnDelete();
        });

        DB::statement('ALTER TABLE trainer_hours ADD CONSTRAINT trainer_hours_weekday_iso CHECK (weekday BETWEEN 1 AND 7)');
        DB::statement('ALTER TABLE trainer_hours ADD CONSTRAINT trainer_hours_in_order CHECK (ends_at > starts_at)');

        Schema::create('trainer_time_off', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('trainer_staff_id');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('reason', 200)->nullable();
            $table->foreignId('added_by_staff_id');
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'trainer_staff_id', 'starts_on']);

            $table->foreign(['organization_id', 'trainer_staff_id'])->references(['organization_id', 'id'])->on('staff')->cascadeOnDelete();
            $table->foreign(['organization_id', 'added_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE trainer_time_off ADD CONSTRAINT trainer_time_off_dates_in_order CHECK (ends_on >= starts_on)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('trainer_time_off');
        Schema::dropIfExists('trainer_hours');
    }
};
