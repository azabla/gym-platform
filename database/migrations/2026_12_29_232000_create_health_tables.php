<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * What platform admins see of the system's health (ADR 0083): how many
     * SMS went out and failed each day, in Addis Ababa's days and with no
     * phone or text; and when each scheduled command last ran well and failed.
     */
    public function up(): void
    {
        Schema::create('sms_counts', function (Blueprint $table) {
            $table->date('day')->primary();
            $table->unsignedInteger('sent')->default(0);
            $table->unsignedInteger('failed')->default(0);
        });

        Schema::create('scheduled_runs', function (Blueprint $table) {
            $table->string('command', 100)->primary();
            $table->timestampTz('succeeded_at')->nullable();
            $table->decimal('seconds', 10, 2)->nullable();
            $table->timestampTz('failed_at')->nullable();
            $table->timestampTz('created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('scheduled_runs');
        Schema::dropIfExists('sms_counts');
    }
};
