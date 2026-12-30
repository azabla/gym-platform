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
     * Shifts staff ask each other to take or exchange (ADR 0085). The rota
     * may make a shift again, so what it was is kept beside its id.
     */
    public function up(): void
    {
        Schema::create('shift_swaps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('staff_id');
            // None while it is offered to everyone and nobody took it yet.
            $table->foreignId('colleague_staff_id')->nullable();
            $table->boolean('is_for_everyone')->default(false);
            $table->foreignId('shift_id')->nullable();
            $table->foreignId('branch_id');
            $table->date('day');
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            // The colleague's shift in return, when they exchange.
            $table->foreignId('back_shift_id')->nullable();
            $table->foreignId('back_branch_id')->nullable();
            $table->date('back_day')->nullable();
            $table->timestampTz('back_starts_at')->nullable();
            $table->timestampTz('back_ends_at')->nullable();
            $table->string('note', 200)->nullable();
            $table->string('status', 20);
            $table->timestampTz('accepted_at')->nullable();
            $table->foreignId('answered_by_staff_id')->nullable();
            $table->timestampTz('answered_at')->nullable();
            $table->string('answer_note', 200)->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'status']);
            $table->index(['organization_id', 'staff_id']);
            $table->index(['organization_id', 'colleague_staff_id']);

            foreach (['staff_id', 'colleague_staff_id', 'answered_by_staff_id'] as $column) {
                $table->foreign(['organization_id', $column])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            }

            foreach (['branch_id', 'back_branch_id'] as $column) {
                $table->foreign(['organization_id', $column])->references(['organization_id', 'id'])->on('branches')->restrictOnDelete();
            }
        });

        foreach (['shift_id', 'back_shift_id'] as $column) {
            DB::statement("ALTER TABLE shift_swaps ADD CONSTRAINT shift_swaps_{$column}_foreign FOREIGN KEY (organization_id, {$column}) REFERENCES shifts (organization_id, id) ON DELETE SET NULL ({$column})");
            DB::statement("CREATE INDEX shift_swaps_{$column}_index ON shift_swaps ({$column})");
        }

        DB::statement('ALTER TABLE shift_swaps ADD CONSTRAINT shift_swaps_between_two CHECK (colleague_staff_id <> staff_id)');
        DB::statement('ALTER TABLE shift_swaps ADD CONSTRAINT shift_swaps_has_a_colleague CHECK (colleague_staff_id IS NOT NULL OR (is_for_everyone AND accepted_at IS NULL))');
        DB::statement('ALTER TABLE shift_swaps ADD CONSTRAINT shift_swaps_back_complete CHECK (num_nonnulls(back_branch_id, back_day, back_starts_at, back_ends_at) IN (0, 4))');

        Schema::table('shifts', function (Blueprint $table) {
            $table->foreignId('swapped_with_staff_id')->nullable();
            $table->foreign(['organization_id', 'swapped_with_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->dropColumn('swapped_with_staff_id');
        });

        Schema::dropIfExists('shift_swaps');
    }
};
