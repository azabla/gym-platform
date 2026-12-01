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
     * A member's place in a class (ADR 0055): booked, or waiting when the
     * class is full (first come, first moved up), then attended or no-show,
     * or cancelled. Booked in the app (no staff member) or at the desk. A
     * member holds one place in a class, cancelled ones aside.
     */
    public function up(): void
    {
        Schema::create('class_bookings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('group_class_id');
            $table->foreignId('member_id');
            $table->string('status', 20);
            $table->foreignId('booked_by_staff_id')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->timestampTz('marked_at')->nullable();
            $table->foreignId('marked_by_staff_id')->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'group_class_id', 'status']);
            $table->index(['organization_id', 'member_id']);

            $table->foreign(['organization_id', 'group_class_id'])->references(['organization_id', 'id'])->on('group_classes')->cascadeOnDelete();
            $table->foreign(['organization_id', 'member_id'])->references(['organization_id', 'id'])->on('members')->restrictOnDelete();
            $table->foreign(['organization_id', 'booked_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'marked_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement("ALTER TABLE class_bookings ADD CONSTRAINT class_bookings_status_known CHECK (status IN ('booked', 'waiting', 'cancelled', 'attended', 'no_show'))");
        DB::statement("CREATE UNIQUE INDEX class_bookings_one_place_per_member ON class_bookings (group_class_id, member_id) WHERE status <> 'cancelled'");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('class_bookings');
    }
};
