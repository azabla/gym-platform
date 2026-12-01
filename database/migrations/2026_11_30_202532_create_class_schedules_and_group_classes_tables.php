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
     * The class timetable (ADR 0055). A class schedule repeats weekly: a class
     * type at a branch on a weekday at a time (the gym's), for so many minutes
     * and places, with an optional room and trainer, from a first day until a
     * last one or until stopped. Each class it gives is created two weeks
     * ahead as a group class, at a moment in UTC, so one can be changed or
     * cancelled on its own; staff also add one-off group classes.
     */
    public function up(): void
    {
        Schema::create('class_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('class_type_id');
            $table->foreignId('branch_id');
            $table->foreignId('trainer_staff_id')->nullable();
            $table->smallInteger('weekday');
            $table->time('starts_at');
            $table->smallInteger('minutes');
            $table->smallInteger('capacity');
            $table->string('room', 100)->nullable();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->timestampTz('stopped_at')->nullable();
            $table->foreignId('created_by_staff_id');
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);

            $table->foreign(['organization_id', 'class_type_id'])->references(['organization_id', 'id'])->on('class_types')->restrictOnDelete();
            $table->foreign(['organization_id', 'branch_id'])->references(['organization_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['organization_id', 'trainer_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'created_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE class_schedules ADD CONSTRAINT class_schedules_weekday_iso CHECK (weekday BETWEEN 1 AND 7)');
        DB::statement('ALTER TABLE class_schedules ADD CONSTRAINT class_schedules_minutes_positive CHECK (minutes > 0)');
        DB::statement('ALTER TABLE class_schedules ADD CONSTRAINT class_schedules_capacity_positive CHECK (capacity > 0)');
        DB::statement('ALTER TABLE class_schedules ADD CONSTRAINT class_schedules_dates_in_order CHECK (ends_on IS NULL OR ends_on >= starts_on)');

        Schema::create('group_classes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('class_schedule_id')->nullable();
            $table->foreignId('class_type_id');
            $table->foreignId('branch_id');
            $table->foreignId('trainer_staff_id')->nullable();
            $table->timestampTz('starts_at');
            $table->smallInteger('minutes');
            $table->smallInteger('capacity');
            $table->string('room', 100)->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignId('cancelled_by_staff_id')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->unique(['class_schedule_id', 'starts_at']);
            $table->index(['organization_id', 'starts_at']);

            $table->foreign(['organization_id', 'class_schedule_id'])->references(['organization_id', 'id'])->on('class_schedules')->restrictOnDelete();
            $table->foreign(['organization_id', 'class_type_id'])->references(['organization_id', 'id'])->on('class_types')->restrictOnDelete();
            $table->foreign(['organization_id', 'branch_id'])->references(['organization_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['organization_id', 'trainer_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'cancelled_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE group_classes ADD CONSTRAINT group_classes_minutes_positive CHECK (minutes > 0)');
        DB::statement('ALTER TABLE group_classes ADD CONSTRAINT group_classes_capacity_positive CHECK (capacity > 0)');
        DB::statement('ALTER TABLE group_classes ADD CONSTRAINT group_classes_cancel_complete CHECK ((cancelled_at IS NULL) = (cancel_reason IS NULL))');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('group_classes');
        Schema::dropIfExists('class_schedules');
    }
};
