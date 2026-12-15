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
     * Announcements that repeat to a saved audience (ADR 0066): what they
     * say, when they repeat, and when they run next. Each run is an
     * announcement, made a day ahead (repeating_announcement_id).
     */
    public function up(): void
    {
        Schema::create('repeating_announcements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('created_by_staff_id');
            $table->foreignId('audience_id');
            $table->string('title', 80);
            $table->string('body', 1000);
            $table->string('frequency', 10);
            $table->unsignedTinyInteger('day');
            $table->string('time', 5);
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->timestampTz('next_run_at')->nullable();
            $table->timestampTz('stopped_at')->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'next_run_at']);

            $table->foreign(['organization_id', 'created_by_staff_id'])
                ->references(['organization_id', 'id'])->on('staff')
                ->restrictOnDelete();
            $table->foreign(['organization_id', 'audience_id'])
                ->references(['organization_id', 'id'])->on('audiences')
                ->restrictOnDelete();
        });

        DB::statement("ALTER TABLE repeating_announcements ADD CONSTRAINT repeating_announcements_frequency CHECK (frequency IN ('monthly', 'weekly'))");

        Schema::table('announcements', function (Blueprint $table) {
            $table->foreignId('repeating_announcement_id')->nullable()->after('audience_id');

            $table->foreign(['organization_id', 'repeating_announcement_id'])
                ->references(['organization_id', 'id'])->on('repeating_announcements')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'repeating_announcement_id']);
            $table->dropColumn('repeating_announcement_id');
        });

        Schema::dropIfExists('repeating_announcements');
    }
};
