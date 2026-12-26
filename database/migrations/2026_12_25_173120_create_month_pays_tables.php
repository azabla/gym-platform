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
     * One person's pay for one month (ADR 0080), from the first thing decided
     * about it. Until it is approved only decisions and typed lines are kept
     * and the rest is worked out each time; approving keeps every line, what
     * the person was paid on and the hours and sessions counted.
     */
    public function up(): void
    {
        Schema::create('month_pays', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('staff_id');
            $table->date('month');
            $table->timestampTz('sent_at')->nullable();
            $table->foreignId('sent_by_staff_id')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->foreignId('approved_by_staff_id')->nullable();
            // The person agreed in writing to more than a third being taken off.
            $table->boolean('agreed_in_writing')->default(false);
            $table->string('basis', 20)->nullable();
            $table->bigInteger('rate_minor')->nullable();
            $table->char('currency', 3)->nullable();
            $table->jsonb('facts')->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->unique(['organization_id', 'staff_id', 'month']);
            $table->index(['organization_id', 'month']);

            $table->foreign(['organization_id', 'staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'sent_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'approved_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE month_pays ADD CONSTRAINT month_pays_are_for_a_month CHECK (EXTRACT(DAY FROM month) = 1)');
        DB::statement('ALTER TABLE month_pays ADD CONSTRAINT month_pays_approved_are_fixed CHECK ((approved_at IS NULL) = (facts IS NULL) AND (approved_at IS NULL) = (basis IS NULL) AND (approved_at IS NULL) = (approved_by_staff_id IS NULL))');

        Schema::create('month_pay_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('month_pay_id');
            $table->string('kind', 20);
            // Below zero when it is taken off; zero for a suggestion left out.
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            // What was suggested when it was decided, to tell when that changed.
            $table->bigInteger('suggested_minor')->nullable();
            $table->boolean('is_taxed')->default(true);
            $table->jsonb('details');
            $table->string('note', 200)->nullable();
            // Who decided or typed it; nobody for what is counted by itself.
            $table->foreignId('by_staff_id')->nullable();
            $table->timestampsTz();

            $table->index(['organization_id', 'month_pay_id']);

            $table->foreign(['organization_id', 'month_pay_id'])->references(['organization_id', 'id'])->on('month_pays')->cascadeOnDelete();
            $table->foreign(['organization_id', 'by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        // Only typed lines may be several of a kind.
        DB::statement("CREATE UNIQUE INDEX month_pay_lines_one_of_a_kind ON month_pay_lines (month_pay_id, kind) WHERE kind NOT IN ('addition', 'deduction')");
        DB::statement("ALTER TABLE month_pay_lines ADD CONSTRAINT month_pay_lines_typed_have_a_reason CHECK (kind NOT IN ('addition', 'deduction') OR (note IS NOT NULL AND by_staff_id IS NOT NULL AND amount_minor <> 0))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('month_pay_lines');
        Schema::dropIfExists('month_pays');
    }
};
