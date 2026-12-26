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
     * What each staff member is paid (ADR 0080), one row a month it changed
     * in, so past months keep what they had; and each gym's own pay settings:
     * income tax and pension, off until its owners turn them on, and what an
     * extra hour is worth.
     */
    public function up(): void
    {
        Schema::create('pay_terms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('staff_id');
            // The first day of the month they start in, and the day itself.
            $table->date('month');
            $table->date('starts_on');
            $table->string('basis', 20);
            $table->bigInteger('amount_minor')->nullable();
            $table->char('currency', 3)->nullable();
            $table->boolean('takes_tax')->default(false);
            $table->boolean('takes_pension')->default(false);
            $table->foreignId('set_by_staff_id');
            $table->timestampsTz();

            $table->unique(['organization_id', 'staff_id', 'month']);

            $table->foreign(['organization_id', 'staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'set_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement("ALTER TABLE pay_terms ADD CONSTRAINT pay_terms_amount_fits_the_basis CHECK ((basis IN ('monthly', 'hourly') AND amount_minor > 0 AND currency IS NOT NULL) OR (basis IN ('sessions', 'none') AND amount_minor IS NULL AND currency IS NULL))");
        DB::statement('ALTER TABLE pay_terms ADD CONSTRAINT pay_terms_start_in_their_month CHECK (EXTRACT(DAY FROM month) = 1 AND starts_on >= month AND EXTRACT(MONTH FROM starts_on) = EXTRACT(MONTH FROM month) AND EXTRACT(YEAR FROM starts_on) = EXTRACT(YEAR FROM month))');

        Schema::create('pay_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->unique()->constrained()->restrictOnDelete();
            $table->boolean('takes_tax');
            $table->boolean('takes_pension');
            $table->smallInteger('extra_hours_percent');
            $table->timestampsTz();
        });

        DB::statement('ALTER TABLE pay_settings ADD CONSTRAINT pay_settings_extra_hours_in_range CHECK (extra_hours_percent BETWEEN 100 AND 300)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pay_settings');
        Schema::dropIfExists('pay_terms');
    }
};
