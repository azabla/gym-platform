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
     * A member's goal for one measure (ADR 0074): from the latest value when
     * set to a target, by an optional day, set by the member (no staff) or a
     * staff member, reached by a later measurement or stopped. One open goal
     * a measure.
     */
    public function up(): void
    {
        Schema::create('progress_goals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('member_id');
            $table->string('measure', 30);
            $table->decimal('start_value', 4, 1);
            $table->decimal('target', 4, 1);
            $table->date('by_on')->nullable();
            $table->unsignedBigInteger('set_by_staff_id')->nullable();
            $table->timestampTz('reached_at')->nullable();
            $table->unsignedBigInteger('reached_by_measurement_id')->nullable();
            $table->timestampTz('stopped_at')->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'member_id']);

            $table->foreign(['organization_id', 'member_id'])->references(['organization_id', 'id'])->on('members')->cascadeOnDelete();
            $table->foreign(['organization_id', 'set_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'reached_by_measurement_id'])->references(['organization_id', 'id'])->on('measurements')->nullOnDelete();
        });

        DB::statement("ALTER TABLE progress_goals ADD CONSTRAINT progress_goals_measure CHECK (measure IN ('weight', 'height', 'body_fat', 'muscle_mass', 'waist', 'chest', 'hips', 'arm', 'thigh', 'resting_heart_rate'))");
        DB::statement('ALTER TABLE progress_goals ADD CONSTRAINT progress_goals_somewhere_to_go CHECK (target <> start_value)');
        DB::statement('ALTER TABLE progress_goals ADD CONSTRAINT progress_goals_reached_or_stopped CHECK (reached_at IS NULL OR stopped_at IS NULL)');
        DB::statement('CREATE UNIQUE INDEX progress_goals_one_open_a_measure ON progress_goals (organization_id, member_id, measure) WHERE reached_at IS NULL AND stopped_at IS NULL');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('progress_goals');
    }
};
