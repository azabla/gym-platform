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
     * Cash expenses paid out of a branch's drawer (ADR 0067) come off the
     * cash count of the staff member who recorded them there, and are kept
     * with that count once it closes. A count keeps the float it expected
     * and the cash paid out, so its sums stand if the float changes later.
     */
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->boolean('from_drawer')->default(false)->after('method');
            $table->unsignedBigInteger('cash_count_id')->nullable()->after('from_drawer');

            $table->index(['organization_id', 'cash_count_id']);
            $table->foreign(['organization_id', 'cash_count_id'])->references(['organization_id', 'id'])->on('cash_counts')->restrictOnDelete();
        });

        DB::statement("ALTER TABLE expenses ADD CONSTRAINT expenses_drawer_cash_at_a_branch CHECK (NOT from_drawer OR (method = 'cash' AND branch_id IS NOT NULL))");

        Schema::table('cash_counts', function (Blueprint $table) {
            $table->bigInteger('float_minor')->default(0)->after('counted_minor');
            $table->bigInteger('paid_out_minor')->default(0)->after('float_minor');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('cash_counts', function (Blueprint $table) {
            $table->dropColumn(['float_minor', 'paid_out_minor']);
        });

        DB::statement('ALTER TABLE expenses DROP CONSTRAINT expenses_drawer_cash_at_a_branch');

        Schema::table('expenses', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'cash_count_id']);
            $table->dropIndex(['organization_id', 'cash_count_id']);
            $table->dropColumn(['from_drawer', 'cash_count_id']);
        });
    }
};
