<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Closing a gym for good (ADR 0048): when it was closed, the day its
 * people's personal data is erased unless it is reopened first, and when
 * that was done.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->timestamp('closed_at')->nullable();
            $table->date('erase_on')->nullable();
            $table->timestamp('erased_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn(['closed_at', 'erase_on', 'erased_at']);
        });
    }
};
