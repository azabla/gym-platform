<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When members are reminded of what ends or is due, and how long codes
     * last (ADR 0082). Days are before the date, or after it when negative;
     * an empty list is no reminder, and no SMS day is no SMS.
     */
    public function up(): void
    {
        Schema::table('gym_rules', function (Blueprint $table) {
            $table->jsonb('membership_reminder_days')->default('[5, 3, 1]');
            $table->unsignedSmallInteger('membership_sms_day')->nullable()->default(3);
            $table->boolean('membership_ended_message')->default(true);
            $table->jsonb('pack_reminder_days')->default('[3, 1]');
            $table->unsignedSmallInteger('pack_sms_day')->nullable();
            $table->jsonb('due_reminder_days')->default('[3, 0, -3]');
            $table->unsignedSmallInteger('reminders_from_hour')->default(9);
            $table->unsignedSmallInteger('promo_code_days')->default(30);
            $table->unsignedSmallInteger('welcome_code_days')->default(30);
            $table->unsignedSmallInteger('reward_code_days')->default(90);
        });
    }

    public function down(): void
    {
        Schema::table('gym_rules', function (Blueprint $table) {
            $table->dropColumn(['membership_reminder_days', 'membership_sms_day', 'membership_ended_message', 'pack_reminder_days', 'pack_sms_day', 'due_reminder_days', 'reminders_from_hour', 'promo_code_days', 'welcome_code_days', 'reward_code_days']);
        });
    }
};
