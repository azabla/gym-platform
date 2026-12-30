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
     * How many days of annual leave staff have (ADR 0085): the gym's number
     * and when its leave year starts, and one person's own number, or extra
     * days in the leave year a date falls in.
     */
    public function up(): void
    {
        Schema::table('gym_rules', function (Blueprint $table) {
            $table->unsignedSmallInteger('annual_leave_days')->default(16);
            $table->string('leave_year_starts', 20)->default('january');
        });

        Schema::create('leave_allowances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('staff_id');
            // Null for the days every year, a date for extra days in the leave year it falls in.
            $table->date('extra_in_year_of')->nullable();
            $table->unsignedSmallInteger('days');
            $table->foreignId('set_by_staff_id');
            $table->timestampsTz();

            $table->foreign(['organization_id', 'staff_id'])->references(['organization_id', 'id'])->on('staff')->cascadeOnDelete();
            $table->foreign(['organization_id', 'set_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement('CREATE UNIQUE INDEX leave_allowances_one_each ON leave_allowances (organization_id, staff_id, extra_in_year_of) NULLS NOT DISTINCT');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('leave_allowances');

        Schema::table('gym_rules', function (Blueprint $table) {
            $table->dropColumn(['annual_leave_days', 'leave_year_starts']);
        });
    }
};
