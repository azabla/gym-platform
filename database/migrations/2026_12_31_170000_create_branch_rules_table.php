<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The numbers one branch has instead of the gym's (ADR 0087). Null is
     * the gym's, and a branch without a row has all of them.
     */
    public function up(): void
    {
        Schema::create('branch_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->unique();
            $table->unsignedSmallInteger('class_cancel_hours')->nullable();
            $table->unsignedSmallInteger('session_cancel_hours')->nullable();
            $table->unsignedSmallInteger('check_in_again_minutes')->nullable();
            $table->unsignedSmallInteger('inside_minutes')->nullable();
            $table->timestampsTz();

            $table->foreign(['organization_id', 'branch_id'])->references(['organization_id', 'id'])->on('branches')->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('branch_rules');
    }
};
