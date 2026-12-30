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
     * What kind of time off it is (ADR 0085), none for time off recorded
     * before kinds were kept. And each day of leave that counts: one the
     * person would have worked, with the minutes they would have, kept as
     * they were when the time off was given.
     */
    public function up(): void
    {
        foreach (['staff_time_off', 'trainer_time_off'] as $timeOff) {
            Schema::table($timeOff, function (Blueprint $table) {
                $table->string('kind', 20)->nullable();
            });
        }

        Schema::create('leave_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('staff_id');
            $table->date('day');
            $table->string('kind', 20);
            $table->unsignedInteger('minutes');
            $table->timestampsTz();

            $table->unique(['organization_id', 'staff_id', 'day']);

            $table->foreign(['organization_id', 'staff_id'])->references(['organization_id', 'id'])->on('staff')->cascadeOnDelete();
        });

        DB::statement('ALTER TABLE leave_days ADD CONSTRAINT leave_days_minutes_not_negative CHECK (minutes >= 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('leave_days');

        foreach (['staff_time_off', 'trainer_time_off'] as $timeOff) {
            Schema::table($timeOff, function (Blueprint $table) {
                $table->dropColumn('kind');
            });
        }
    }
};
