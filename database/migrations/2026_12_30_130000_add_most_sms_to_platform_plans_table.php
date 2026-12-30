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
     * The most SMS a month a gym on the plan may send (ADR 0084), null for no
     * limit, as every plan there is. A lower one set while gyms are on the
     * plan waits in most_sms_next for the 1st of the next month.
     */
    public function up(): void
    {
        Schema::table('platform_plans', function (Blueprint $table) {
            $table->integer('most_sms')->nullable();
            $table->integer('most_sms_next')->nullable();
            $table->date('most_sms_next_from')->nullable();
        });

        DB::statement('ALTER TABLE platform_plans ADD CONSTRAINT platform_plans_sms_from_one CHECK (COALESCE(most_sms, 1) >= 1 AND COALESCE(most_sms_next, 1) >= 1)');
        DB::statement('ALTER TABLE platform_plans ADD CONSTRAINT platform_plans_next_sms_has_a_day CHECK ((most_sms_next IS NULL) = (most_sms_next_from IS NULL))');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('platform_plans', function (Blueprint $table) {
            $table->dropColumn(['most_sms', 'most_sms_next', 'most_sms_next_from']);
        });
    }
};
