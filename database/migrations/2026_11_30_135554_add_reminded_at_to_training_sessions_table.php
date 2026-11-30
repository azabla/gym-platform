<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * When the member was reminded of a booked session, so each is reminded
     * once, about two hours before (ADR 0052).
     */
    public function up(): void
    {
        Schema::table('training_sessions', function (Blueprint $table) {
            $table->timestampTz('reminded_at')->nullable()->after('cancelled_by_staff_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('training_sessions', function (Blueprint $table) {
            $table->dropColumn('reminded_at');
        });
    }
};
