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
     * Allowances added to someone's pay every month, and amounts taken off it
     * (ADR 0086). A change ends the row the month before and starts another,
     * so past months keep what they had.
     */
    public function up(): void
    {
        Schema::create('repeating_amounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('staff_id');
            $table->string('kind', 20);
            $table->string('name', 60);
            $table->bigInteger('amount_minor');
            // How much of an allowance no income tax is taken from, as the gym's accountant says.
            $table->bigInteger('untaxed_minor')->default(0);
            $table->char('currency', 3);
            $table->date('first_month');
            // None while it carries on.
            $table->date('last_month')->nullable();
            // The first days of single months it doesn't count in.
            $table->jsonb('months_left_out')->default('[]');
            $table->foreignId('set_by_staff_id');
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'staff_id']);

            $table->foreign(['organization_id', 'staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'set_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement("ALTER TABLE repeating_amounts ADD CONSTRAINT repeating_amounts_in_range CHECK (amount_minor > 0 AND untaxed_minor BETWEEN 0 AND amount_minor AND (kind = 'allowance' OR (kind = 'repeating_deduction' AND untaxed_minor = 0)))");
        DB::statement('ALTER TABLE repeating_amounts ADD CONSTRAINT repeating_amounts_by_the_month CHECK (EXTRACT(DAY FROM first_month) = 1 AND (last_month IS NULL OR (EXTRACT(DAY FROM last_month) = 1 AND last_month >= first_month)))');

        // Someone may have several of these too.
        DB::statement('DROP INDEX month_pay_lines_one_of_a_kind');
        DB::statement("CREATE UNIQUE INDEX month_pay_lines_one_of_a_kind ON month_pay_lines (month_pay_id, kind) WHERE kind NOT IN ('addition', 'deduction', 'allowance', 'repeating_deduction')");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement("DELETE FROM month_pay_lines WHERE kind IN ('allowance', 'repeating_deduction')");
        DB::statement('DROP INDEX month_pay_lines_one_of_a_kind');
        DB::statement("CREATE UNIQUE INDEX month_pay_lines_one_of_a_kind ON month_pay_lines (month_pay_id, kind) WHERE kind NOT IN ('addition', 'deduction')");

        Schema::dropIfExists('repeating_amounts');
    }
};
