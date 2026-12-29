<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The numbers a gym's owners set for themselves (ADR 0082). A gym
     * without a row has the ones every gym starts with.
     */
    public function up(): void
    {
        Schema::create('gym_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('class_cancel_hours')->default(2);
            $table->unsignedSmallInteger('session_cancel_hours')->default(12);
            // Null for no reminder.
            $table->unsignedSmallInteger('class_reminder_hours')->nullable()->default(2);
            $table->unsignedSmallInteger('session_reminder_hours')->nullable()->default(2);
            $table->unsignedSmallInteger('check_in_again_minutes')->default(5);
            $table->unsignedSmallInteger('inside_minutes')->default(90);
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gym_rules');
    }
};
