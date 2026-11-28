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
     * An expense the gym pays every month, such as rent or a salary (ADR
     * 0047): recorded by itself on its day of the month (1 to 28) from its
     * first day until it ends or is stopped. Each recorded expense points at
     * it, and only one may be recorded for a day.
     */
    public function up(): void
    {
        Schema::create('repeating_expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('expense_category_id');
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('method', 20);
            $table->string('payee')->nullable();
            $table->text('note')->nullable();
            $table->smallInteger('day_of_month');
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->date('last_recorded_on')->nullable();
            $table->unsignedBigInteger('created_by_staff_id');
            $table->timestampTz('stopped_at')->nullable();
            $table->unsignedBigInteger('stopped_by_staff_id')->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'branch_id'])->references(['organization_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['organization_id', 'expense_category_id'])->references(['organization_id', 'id'])->on('expense_categories')->restrictOnDelete();
            $table->foreign(['organization_id', 'created_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'stopped_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE repeating_expenses ADD CONSTRAINT repeating_expenses_amount_positive CHECK (amount_minor > 0)');
        DB::statement('ALTER TABLE repeating_expenses ADD CONSTRAINT repeating_expenses_day CHECK (day_of_month BETWEEN 1 AND 28)');
        DB::statement('ALTER TABLE repeating_expenses ADD CONSTRAINT repeating_expenses_ends_after_start CHECK (ends_on IS NULL OR ends_on >= starts_on)');
        DB::statement('ALTER TABLE repeating_expenses ADD CONSTRAINT repeating_expenses_stopped_together CHECK ((stopped_at IS NULL) = (stopped_by_staff_id IS NULL))');

        Schema::table('expenses', function (Blueprint $table) {
            $table->unsignedBigInteger('repeating_expense_id')->nullable();

            $table->foreign(['organization_id', 'repeating_expense_id'])->references(['organization_id', 'id'])->on('repeating_expenses')->restrictOnDelete();
        });

        DB::statement('CREATE UNIQUE INDEX expenses_repeating_once_a_day ON expenses (repeating_expense_id, paid_on) WHERE repeating_expense_id IS NOT NULL');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'repeating_expense_id']);
            $table->dropColumn('repeating_expense_id');
        });

        Schema::dropIfExists('repeating_expenses');
    }
};
