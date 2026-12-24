<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A member who chooses to pay another amount (ADR 0077), or another
     * training or class pass than the one they started to buy, cancels their
     * own unpaid link. So any link the member opened, with no staff member
     * who created it, may be cancelled with no staff member who cancelled it,
     * not only one to buy a plan. Links staff created are still cancelled by
     * staff only.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE payment_links DROP CONSTRAINT payment_links_cancellation_complete');
        DB::statement('ALTER TABLE payment_links ADD CONSTRAINT payment_links_cancellation_complete CHECK ((cancelled_by_staff_id IS NULL OR cancelled_at IS NOT NULL) AND (cancelled_at IS NULL OR cancelled_by_staff_id IS NOT NULL OR created_by_staff_id IS NULL))');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE payment_links DROP CONSTRAINT payment_links_cancellation_complete');
        DB::statement('ALTER TABLE payment_links ADD CONSTRAINT payment_links_cancellation_complete CHECK ((cancelled_by_staff_id IS NULL OR cancelled_at IS NOT NULL) AND (cancelled_at IS NULL OR cancelled_by_staff_id IS NOT NULL OR plan_id IS NOT NULL))');
    }
};
