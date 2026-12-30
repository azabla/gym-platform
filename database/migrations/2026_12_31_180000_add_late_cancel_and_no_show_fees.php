<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const FEES = ['class_late_cancel_fee', 'class_no_show_fee', 'session_late_cancel_fee', 'session_no_show_fee'];

    /**
     * Run the migrations.
     *
     * What a member pays for cancelling late or not coming (ADR 0087), in
     * minor units: the gym's, none at first, a branch's own, null for the
     * gym's, and what each place and session was booked with, null for none.
     */
    public function up(): void
    {
        Schema::table('gym_rules', function (Blueprint $table) {
            foreach (self::FEES as $fee) {
                $table->unsignedInteger($fee)->default(0);
            }
        });

        Schema::table('branch_rules', function (Blueprint $table) {
            foreach (self::FEES as $fee) {
                $table->unsignedInteger($fee)->nullable();
            }
        });

        foreach (['class_bookings', 'training_sessions'] as $booked) {
            Schema::table($booked, function (Blueprint $table) {
                $table->unsignedInteger('late_cancel_fee_minor')->nullable();
                $table->unsignedInteger('no_show_fee_minor')->nullable();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['gym_rules', 'branch_rules'] as $rules) {
            Schema::table($rules, fn (Blueprint $table) => $table->dropColumn(self::FEES));
        }

        foreach (['class_bookings', 'training_sessions'] as $booked) {
            Schema::table($booked, fn (Blueprint $table) => $table->dropColumn(['late_cancel_fee_minor', 'no_show_fee_minor']));
        }
    }
};
