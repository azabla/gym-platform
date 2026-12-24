<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * When the branch's owners and managers were told that nobody had come
     * for the shift, so they are told once (ADR 0079).
     */
    public function up(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->timestampTz('late_told_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->dropColumn('late_told_at');
        });
    }
};
