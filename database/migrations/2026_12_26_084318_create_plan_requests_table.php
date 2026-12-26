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
     * An owner asking the platform for another plan (ADR 0081), until a
     * platform admin accepts or declines it or an owner takes it back. A gym
     * has one waiting at a time. The composite key keeps it asked by the
     * gym's own staff.
     */
    public function up(): void
    {
        Schema::create('plan_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('platform_plan_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('asked_by_staff_id');
            $table->text('note')->nullable();
            $table->string('outcome', 20)->nullable();
            $table->timestampTz('answered_at')->nullable();
            $table->foreignId('answered_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('decline_reason')->nullable();
            $table->timestampsTz();

            $table->foreign(['organization_id', 'asked_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->index(['organization_id', 'created_at']);
        });

        DB::statement('CREATE UNIQUE INDEX plan_requests_one_waiting ON plan_requests (organization_id) WHERE answered_at IS NULL');
        DB::statement('ALTER TABLE plan_requests ADD CONSTRAINT plan_requests_answered_with_outcome CHECK ((answered_at IS NULL) = (outcome IS NULL))');
        DB::statement("ALTER TABLE plan_requests ADD CONSTRAINT plan_requests_declined_with_reason CHECK ((decline_reason IS NOT NULL) = (outcome IS NOT DISTINCT FROM 'declined'))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('plan_requests');
    }
};
