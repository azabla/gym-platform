<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Erasing a closed gym (ADR 0048): when its owners were reminded a week
 * before, and the money log, still never changed, may now be deleted for a
 * gym marked erased, as its entries name its people.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->timestamp('erase_reminder_sent_at')->nullable();
        });

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION activity_records_are_kept() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' AND EXISTS (SELECT 1 FROM organizations WHERE id = OLD.organization_id AND erased_at IS NOT NULL) THEN
                    RETURN OLD;
                END IF;

                RAISE EXCEPTION 'Activity records are never changed or deleted.';
            END;
            $$
            SQL);
    }

    public function down(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION activity_records_are_kept() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Activity records are never changed or deleted.';
            END;
            $$
            SQL);

        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn('erase_reminder_sent_at');
        });
    }
};
