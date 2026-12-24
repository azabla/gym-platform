<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * When a member changes plan, what they paid for the part they didn't use
     * moves to the new membership as two entries, out of the old one and into
     * the new one (ADR 0078). No money changes hands, so like cash they have
     * no transaction number.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE payments DROP CONSTRAINT payments_reference_unless_cash');
        DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_reference_unless_cash CHECK ((method IN ('cash', 'brought_in', 'plan_change')) = (reference IS NULL))");
        DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_plan_change_moves_between_memberships CHECK (method <> 'plan_change' OR membership_id IS NOT NULL)");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE payments DROP CONSTRAINT payments_plan_change_moves_between_memberships');
        DB::statement('ALTER TABLE payments DROP CONSTRAINT payments_reference_unless_cash');
        DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_reference_unless_cash CHECK ((method IN ('cash', 'brought_in')) = (reference IS NULL))");
    }
};
