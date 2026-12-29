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
     * What platform admins did (ADR 0083): with gyms, their billing, plans,
     * holidays and each other. Each row says who (no one when it was done
     * with a command on the server), which gym when there is one, and what
     * changed. Rows are written in the same transaction as the action and
     * never changed or deleted.
     */
    public function up(): void
    {
        Schema::create('platform_activity', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('organization_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('action', 40);
            $table->jsonb('details');
            $table->timestampTz('occurred_at');

            $table->index('occurred_at');
            $table->index(['organization_id', 'occurred_at']);
        });

        // The log is only ever added to.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION platform_activity_is_kept() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'What platform admins did is never changed or deleted.';
            END;
            $$ LANGUAGE plpgsql
            SQL);
        DB::statement('CREATE TRIGGER platform_activity_is_kept BEFORE UPDATE OR DELETE ON platform_activity FOR EACH ROW EXECUTE FUNCTION platform_activity_is_kept()');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('platform_activity');
        DB::statement('DROP FUNCTION IF EXISTS platform_activity_is_kept()');
    }
};
