<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * When the gym's owners were told what their plan lacks before the free
     * trial, which has everything, ends (ADR 0081). A longer trial clears it.
     */
    public function up(): void
    {
        Schema::table('gym_subscriptions', function (Blueprint $table) {
            $table->timestampTz('trial_reminder_sent_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('gym_subscriptions', function (Blueprint $table) {
            $table->dropColumn('trial_reminder_sent_at');
        });
    }
};
