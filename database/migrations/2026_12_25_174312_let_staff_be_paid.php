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
     * Paying staff (ADR 0080): when and how each approved month was paid,
     * advances and over how many months they are taken back, and the income
     * tax and pension paid over to the authorities. Each is an expense of the
     * whole gym that says what it was for and names nobody.
     */
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            // What of staff pay it was for, and the month: "pay" and 2026-12-01.
            $table->string('staff_pay_kind', 20)->nullable();
            $table->date('staff_pay_month')->nullable();
        });

        DB::statement('ALTER TABLE expenses ADD CONSTRAINT expenses_for_staff_pay_are_the_whole_gyms CHECK ((staff_pay_kind IS NULL) = (staff_pay_month IS NULL) AND (staff_pay_kind IS NULL OR (branch_id IS NULL AND payee IS NULL)))');

        Schema::table('month_pays', function (Blueprint $table) {
            $table->timestampTz('paid_at')->nullable();
            $table->foreignId('paid_by_staff_id')->nullable();
            $table->date('paid_on')->nullable();
            $table->string('paid_method', 20)->nullable();
            $table->string('paid_reference', 100)->nullable();
            // None when there was nothing left to pay out, such as when an advance took it all.
            $table->foreignId('expense_id')->nullable();

            $table->foreign(['organization_id', 'paid_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'expense_id'])->references(['organization_id', 'id'])->on('expenses')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE month_pays ADD CONSTRAINT month_pays_paid_were_approved CHECK (paid_at IS NULL OR approved_at IS NOT NULL)');
        DB::statement('ALTER TABLE month_pays ADD CONSTRAINT month_pays_paid_together CHECK ((paid_at IS NULL) = (paid_on IS NULL) AND (paid_at IS NULL) = (paid_method IS NULL) AND (paid_at IS NULL) = (paid_by_staff_id IS NULL) AND (expense_id IS NULL OR paid_at IS NOT NULL))');

        Schema::create('salary_advances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('staff_id');
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->date('given_on');
            $table->string('method', 20);
            $table->string('reference', 100)->nullable();
            $table->string('note', 200)->nullable();
            // Taken back in equal parts over this many months, from this one.
            $table->smallInteger('months');
            $table->date('first_month');
            $table->foreignId('given_by_staff_id');
            $table->foreignId('expense_id');
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignId('cancelled_by_staff_id')->nullable();
            $table->string('cancel_reason', 200)->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'staff_id']);

            $table->foreign(['organization_id', 'staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'given_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'cancelled_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'expense_id'])->references(['organization_id', 'id'])->on('expenses')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE salary_advances ADD CONSTRAINT salary_advances_in_range CHECK (amount_minor > 0 AND months BETWEEN 1 AND 12 AND EXTRACT(DAY FROM first_month) = 1)');
        DB::statement('ALTER TABLE salary_advances ADD CONSTRAINT salary_advances_cancelled_together CHECK ((cancelled_at IS NULL) = (cancelled_by_staff_id IS NULL) AND (cancelled_at IS NULL) = (cancel_reason IS NULL))');

        Schema::create('authority_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('kind', 20);
            $table->date('month');
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->foreignId('recorded_by_staff_id');
            $table->foreignId('expense_id');
            $table->timestampTz('undone_at')->nullable();
            $table->foreignId('undone_by_staff_id')->nullable();
            $table->timestampsTz();

            $table->index(['organization_id', 'month']);

            $table->foreign(['organization_id', 'recorded_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'undone_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'expense_id'])->references(['organization_id', 'id'])->on('expenses')->restrictOnDelete();
        });

        DB::statement("ALTER TABLE authority_payments ADD CONSTRAINT authority_payments_of_tax_or_pension CHECK (kind IN ('income_tax', 'pension') AND amount_minor > 0 AND EXTRACT(DAY FROM month) = 1)");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('authority_payments');
        Schema::dropIfExists('salary_advances');

        DB::statement('ALTER TABLE month_pays DROP CONSTRAINT month_pays_paid_together');
        DB::statement('ALTER TABLE month_pays DROP CONSTRAINT month_pays_paid_were_approved');

        Schema::table('month_pays', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'paid_by_staff_id']);
            $table->dropForeign(['organization_id', 'expense_id']);
            $table->dropColumn(['paid_at', 'paid_by_staff_id', 'paid_on', 'paid_method', 'paid_reference', 'expense_id']);
        });

        DB::statement('ALTER TABLE expenses DROP CONSTRAINT expenses_for_staff_pay_are_the_whole_gyms');

        Schema::table('expenses', function (Blueprint $table) {
            $table->dropColumn(['staff_pay_kind', 'staff_pay_month']);
        });
    }
};
