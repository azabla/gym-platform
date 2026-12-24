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
     * Staff clocking in and out (ADR 0079): the screens that show a branch's
     * code, each with its own secret, encrypted; when each person came and
     * went, one at a time; what was corrected in those times, by whom and
     * why; and after how many minutes a gym calls someone late.
     */
    public function up(): void
    {
        Schema::create('clock_in_screens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id');
            $table->string('name', 60);
            // What the browser holds, hashed; the secret its codes are made from, encrypted.
            $table->string('token_hash', 64)->unique();
            $table->text('secret');
            $table->foreignId('set_up_by_staff_id');
            $table->timestampTz('last_seen_at')->nullable();
            $table->timestampTz('removed_at')->nullable();
            $table->timestampsTz();

            $table->index(['organization_id', 'branch_id']);

            $table->foreign(['organization_id', 'branch_id'])->references(['organization_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['organization_id', 'set_up_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        Schema::create('clock_ins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('staff_id');
            $table->foreignId('branch_id');
            $table->timestampTz('clocked_in_at');
            $table->timestampTz('clocked_out_at')->nullable();
            // Who recorded it, when it wasn't the person themselves with the branch's code.
            $table->foreignId('recorded_by_staff_id')->nullable();
            // They forgot to clock out, so it was closed for them and is to be checked.
            $table->timestampTz('closed_for_them_at')->nullable();
            $table->timestampTz('removed_at')->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'staff_id', 'clocked_in_at']);
            $table->index(['organization_id', 'branch_id', 'clocked_in_at']);

            $table->foreign(['organization_id', 'staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'branch_id'])->references(['organization_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['organization_id', 'recorded_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE clock_ins ADD CONSTRAINT clock_ins_in_order CHECK (clocked_out_at >= clocked_in_at)');
        DB::statement('ALTER TABLE clock_ins ADD CONSTRAINT clock_ins_closed_for_them_are_out CHECK (closed_for_them_at IS NULL OR clocked_out_at IS NOT NULL)');
        DB::statement('ALTER TABLE clock_ins ADD CONSTRAINT clock_ins_one_at_a_time EXCLUDE USING gist (staff_id WITH =, tstzrange(clocked_in_at, clocked_out_at) WITH &&) WHERE (removed_at IS NULL)');

        Schema::create('clock_in_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('clock_in_id');
            $table->foreignId('changed_by_staff_id');
            $table->string('reason', 200);
            // The times before the change, and after it unless it was removed.
            $table->timestampTz('was_in_at')->nullable();
            $table->timestampTz('was_out_at')->nullable();
            $table->timestampTz('in_at')->nullable();
            $table->timestampTz('out_at')->nullable();
            $table->timestampsTz();

            $table->index(['organization_id', 'clock_in_id']);

            $table->foreign(['organization_id', 'clock_in_id'])->references(['organization_id', 'id'])->on('clock_ins')->restrictOnDelete();
            $table->foreign(['organization_id', 'changed_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        Schema::create('shift_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->unique()->constrained()->restrictOnDelete();
            $table->smallInteger('late_after_minutes');
            $table->timestampsTz();
        });

        DB::statement('ALTER TABLE shift_settings ADD CONSTRAINT shift_settings_late_in_range CHECK (late_after_minutes BETWEEN 0 AND 120)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('shift_settings');
        Schema::dropIfExists('clock_in_changes');
        Schema::dropIfExists('clock_ins');
        Schema::dropIfExists('clock_in_screens');
    }
};
