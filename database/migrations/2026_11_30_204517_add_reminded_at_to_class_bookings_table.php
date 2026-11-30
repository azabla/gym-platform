<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * When the member was reminded of a class they booked, so each place is
     * reminded once, about two hours before (ADR 0055).
     */
    public function up(): void
    {
        Schema::table('class_bookings', function (Blueprint $table) {
            $table->timestampTz('reminded_at')->nullable()->after('marked_by_staff_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('class_bookings', function (Blueprint $table) {
            $table->dropColumn('reminded_at');
        });
    }
};
