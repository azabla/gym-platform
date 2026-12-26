<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Every feature there is as this runs: the plans from before keep them all. */
    private const FEATURES = ['classes', 'training', 'progress', 'shifts', 'staff_pay', 'shop', 'invoices', 'online_payments', 'offers', 'leads', 'insights'];

    /**
     * Run the migrations.
     *
     * What each platform plan includes (ADR 0081): its features, and the most
     * members, branches and staff a gym on it may have, null for as many as
     * it likes. The plans there are include everything, as before.
     */
    public function up(): void
    {
        Schema::table('platform_plans', function (Blueprint $table) {
            $table->jsonb('features')->default('[]');
            $table->integer('most_members')->nullable();
            $table->integer('most_branches')->nullable();
            $table->integer('most_staff')->nullable();
        });

        DB::table('platform_plans')->update(['features' => json_encode(self::FEATURES)]);

        DB::statement("ALTER TABLE platform_plans ADD CONSTRAINT platform_plans_features_are_a_list CHECK (jsonb_typeof(features) = 'array')");
        DB::statement('ALTER TABLE platform_plans ADD CONSTRAINT platform_plans_limits_from_one CHECK (COALESCE(most_members, 1) >= 1 AND COALESCE(most_branches, 1) >= 1 AND COALESCE(most_staff, 1) >= 1)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('platform_plans', function (Blueprint $table) {
            $table->dropColumn(['features', 'most_members', 'most_branches', 'most_staff']);
        });
    }
};
