<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The few check-ins a phone and the server disagreed about are counted on
 * the dashboard and in the list's filter: without this, by reading every
 * visit the gym ever had (ADR 0088).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE INDEX check_ins_to_review_index ON check_ins (organization_id, branch_id) WHERE server_disagrees');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX check_ins_to_review_index');
    }
};
