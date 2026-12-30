<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * What is wrong with the system (ADR 0084): one row for each problem,
     * used again when it comes back, naming no gym or person; and how many
     * SMS went out and failed in each five minutes, kept two days, to tell
     * when they stop going out.
     */
    public function up(): void
    {
        Schema::create('platform_alerts', function (Blueprint $table) {
            $table->string('key', 150)->primary();
            $table->string('problem', 40);
            $table->jsonb('details');
            $table->timestampTz('started_at');
            $table->timestampTz('over_at')->nullable();
            $table->timestampTz('texted_at')->nullable();
        });

        Schema::create('sms_recent_counts', function (Blueprint $table) {
            $table->timestampTz('since')->primary();
            $table->unsignedInteger('sent')->default(0);
            $table->unsignedInteger('failed')->default(0);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sms_recent_counts');
        Schema::dropIfExists('platform_alerts');
    }
};
