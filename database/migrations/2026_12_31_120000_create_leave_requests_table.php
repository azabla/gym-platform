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
     * Time off staff asked for, and what an owner or manager answered (ADR
     * 0085). The time off itself is only made once it is approved.
     */
    public function up(): void
    {
        Schema::create('leave_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('staff_id');
            $table->string('kind', 20)->nullable();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('reason', 200)->nullable();
            $table->string('status', 20);
            $table->foreignId('answered_by_staff_id')->nullable();
            $table->timestampTz('answered_at')->nullable();
            $table->string('answer_note', 200)->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'status']);
            $table->index(['organization_id', 'staff_id']);

            $table->foreign(['organization_id', 'staff_id'])->references(['organization_id', 'id'])->on('staff')->cascadeOnDelete();
            $table->foreign(['organization_id', 'answered_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE leave_requests ADD CONSTRAINT leave_requests_dates_in_order CHECK (ends_on >= starts_on)');
        DB::statement("ALTER TABLE leave_requests ADD CONSTRAINT leave_requests_answer_complete CHECK ((status IN ('approved', 'refused')) = (answered_by_staff_id IS NOT NULL) AND (answered_by_staff_id IS NULL) = (answered_at IS NULL))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('leave_requests');
    }
};
