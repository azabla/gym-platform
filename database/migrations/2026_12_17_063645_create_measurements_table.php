<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The measures a measurement holds, with the limits each is kept within
     * (Measure in the Training domain).
     *
     * @var array<string, array{0: float, 1: float}>
     */
    private const LIMITS = [
        'weight' => [20, 400],
        'height' => [50, 250],
        'body_fat' => [2, 75],
        'muscle_mass' => [5, 200],
        'waist' => [30, 250],
        'chest' => [40, 250],
        'hips' => [40, 250],
        'arm' => [10, 100],
        'thigh' => [20, 150],
        'resting_heart_rate' => [25, 220],
    ];

    /**
     * Run the migrations.
     *
     * A member's body measurements (ADR 0074): the day taken, any of a fixed
     * set of measures, at least one, a note, and the staff member who
     * recorded it, or none when the member did in the app.
     */
    public function up(): void
    {
        Schema::create('measurements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('member_id');
            $table->date('taken_on');

            foreach (array_keys(self::LIMITS) as $measure) {
                $measure === 'resting_heart_rate'
                    ? $table->unsignedSmallInteger($measure)->nullable()
                    : $table->decimal($measure, 4, 1)->nullable();
            }

            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('recorded_by_staff_id')->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'member_id', 'taken_on']);

            $table->foreign(['organization_id', 'member_id'])->references(['organization_id', 'id'])->on('members')->cascadeOnDelete();
            $table->foreign(['organization_id', 'recorded_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        $anyMeasure = implode(' OR ', array_map(fn (string $measure): string => "{$measure} IS NOT NULL", array_keys(self::LIMITS)));
        DB::statement("ALTER TABLE measurements ADD CONSTRAINT measurements_measure_something CHECK ({$anyMeasure})");

        foreach (self::LIMITS as $measure => [$least, $most]) {
            DB::statement("ALTER TABLE measurements ADD CONSTRAINT measurements_{$measure}_in_range CHECK ({$measure} IS NULL OR {$measure} BETWEEN {$least} AND {$most})");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('measurements');
    }
};
