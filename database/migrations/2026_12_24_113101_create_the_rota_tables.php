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
     * Who works when (ADR 0079). Each person's week: windows of a weekday (1
     * is Monday, 7 is Sunday) at a branch, in the gym's time zone, where
     * ending earlier than starting means the next morning. Their time off, a
     * day or a range. And their shifts, made four weeks ahead from the week,
     * each at its own moments, so past ones keep the hours they had. Nobody
     * is in two places at once; it needs the btree_gist extension, there
     * since memberships.
     */
    public function up(): void
    {
        Schema::create('staff_hours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('staff_id');
            $table->foreignId('branch_id');
            $table->smallInteger('weekday');
            $table->time('starts_at');
            $table->time('ends_at');
            $table->timestampsTz();

            $table->index(['organization_id', 'staff_id', 'weekday']);

            $table->foreign(['organization_id', 'staff_id'])->references(['organization_id', 'id'])->on('staff')->cascadeOnDelete();
            $table->foreign(['organization_id', 'branch_id'])->references(['organization_id', 'id'])->on('branches')->cascadeOnDelete();
        });

        DB::statement('ALTER TABLE staff_hours ADD CONSTRAINT staff_hours_weekday_iso CHECK (weekday BETWEEN 1 AND 7)');
        DB::statement('ALTER TABLE staff_hours ADD CONSTRAINT staff_hours_last_some_time CHECK (ends_at <> starts_at)');

        Schema::create('staff_time_off', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('staff_id');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('reason', 200)->nullable();
            $table->foreignId('added_by_staff_id');
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'staff_id', 'starts_on']);

            $table->foreign(['organization_id', 'staff_id'])->references(['organization_id', 'id'])->on('staff')->cascadeOnDelete();
            $table->foreign(['organization_id', 'added_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE staff_time_off ADD CONSTRAINT staff_time_off_dates_in_order CHECK (ends_on >= starts_on)');

        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('staff_id');
            $table->foreignId('branch_id');
            // The gym's date it starts on.
            $table->date('day');
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            // Added or changed by hand for this day only, so the week leaves the day alone.
            $table->timestampTz('changed_at')->nullable();
            $table->foreignId('changed_by_staff_id')->nullable();
            $table->string('note', 200)->nullable();
            // Not expected after all: by hand, or because of time off recorded once it had started.
            $table->timestampTz('taken_off_at')->nullable();
            $table->foreignId('staff_time_off_id')->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'staff_id', 'day']);
            $table->index(['organization_id', 'branch_id', 'day']);

            $table->foreign(['organization_id', 'staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'branch_id'])->references(['organization_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['organization_id', 'changed_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'staff_time_off_id'])->references(['organization_id', 'id'])->on('staff_time_off')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE shifts ADD CONSTRAINT shifts_in_order CHECK (ends_at > starts_at)');
        DB::statement('ALTER TABLE shifts ADD CONSTRAINT shifts_change_complete CHECK ((changed_at IS NULL) = (changed_by_staff_id IS NULL))');
        DB::statement('ALTER TABLE shifts ADD CONSTRAINT shifts_time_off_takes_them_off CHECK (staff_time_off_id IS NULL OR taken_off_at IS NOT NULL)');
        DB::statement('ALTER TABLE shifts ADD CONSTRAINT shifts_one_at_a_time EXCLUDE USING gist (staff_id WITH =, tstzrange(starts_at, ends_at) WITH &&) WHERE (taken_off_at IS NULL)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('shifts');
        Schema::dropIfExists('staff_time_off');
        Schema::dropIfExists('staff_hours');
    }
};
