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
     * A session of a training pack (ADR 0052): asked for by the member or
     * booked by staff, at a time stored in UTC, for so many minutes, then done,
     * missed (no-show), cancelled or declined. Done and no-show sessions use up
     * one of the pack's sessions. The member and trainer are kept on the row so
     * a trainer's day and a member's history are one query.
     */
    public function up(): void
    {
        Schema::create('training_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('training_pack_id');
            $table->foreignId('member_id');
            $table->foreignId('trainer_staff_id');
            $table->timestampTz('starts_at');
            $table->smallInteger('minutes');
            $table->string('status', 20);
            $table->boolean('requested_by_member')->default(false);
            $table->foreignId('booked_by_staff_id')->nullable();
            $table->timestampTz('marked_at')->nullable();
            $table->foreignId('marked_by_staff_id')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignId('cancelled_by_staff_id')->nullable();
            $table->text('note')->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'training_pack_id']);
            $table->index(['organization_id', 'trainer_staff_id', 'starts_at']);
            $table->index(['organization_id', 'member_id', 'starts_at']);

            $table->foreign(['organization_id', 'training_pack_id'])->references(['organization_id', 'id'])->on('training_packs')->restrictOnDelete();
            $table->foreign(['organization_id', 'member_id'])->references(['organization_id', 'id'])->on('members')->restrictOnDelete();
            $table->foreign(['organization_id', 'trainer_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'booked_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'marked_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'cancelled_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE training_sessions ADD CONSTRAINT training_sessions_minutes_positive CHECK (minutes > 0)');
        DB::statement("ALTER TABLE training_sessions ADD CONSTRAINT training_sessions_status_known CHECK (status IN ('requested', 'booked', 'done', 'no_show', 'cancelled', 'declined'))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('training_sessions');
    }
};
