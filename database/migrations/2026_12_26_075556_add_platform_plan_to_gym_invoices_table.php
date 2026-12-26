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
     * The plan each invoice was issued on (ADR 0081): a gym keeps that
     * plan's features to the end of the invoice's period, even once it has
     * moved to a smaller one. Invoices from before are matched by the plan's
     * name, and left without one when the plan has been renamed since.
     */
    public function up(): void
    {
        Schema::table('gym_invoices', function (Blueprint $table) {
            $table->foreignId('platform_plan_id')->nullable()->constrained()->restrictOnDelete();
        });

        DB::statement('UPDATE gym_invoices SET platform_plan_id = platform_plans.id FROM platform_plans WHERE lower(platform_plans.name) = lower(gym_invoices.plan_name)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('gym_invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('platform_plan_id');
        });
    }
};
