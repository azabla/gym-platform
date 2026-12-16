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
     * Cash a staff member took out of their drawer at a branch and handed to
     * an owner, manager or accountant, or banked (ADR 0070). It comes off
     * their next cash count there, and stays with that count once it closes;
     * a person confirms what they were handed. The count keeps what was
     * handed over, so its sums stand.
     */
    public function up(): void
    {
        Schema::create('cash_handovers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('staff_id');
            $table->string('kind', 10);
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->unsignedBigInteger('to_staff_id')->nullable();
            $table->string('bank_reference', 100)->nullable();
            $table->string('slip_path')->nullable();
            $table->string('note', 1000)->nullable();
            $table->timestampTz('handed_at');
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by_staff_id')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestampTz('flagged_unconfirmed_at')->nullable();
            $table->unsignedBigInteger('cash_count_id')->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'handed_at']);
            $table->foreign(['organization_id', 'branch_id'])->references(['organization_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['organization_id', 'staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'to_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'cancelled_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'cash_count_id'])->references(['organization_id', 'id'])->on('cash_counts')->restrictOnDelete();
        });

        DB::statement("ALTER TABLE cash_handovers ADD CONSTRAINT cash_handovers_kind CHECK ((kind = 'to_staff' AND to_staff_id IS NOT NULL AND bank_reference IS NULL) OR (kind = 'banked' AND to_staff_id IS NULL AND bank_reference IS NOT NULL))");
        DB::statement('ALTER TABLE cash_handovers ADD CONSTRAINT cash_handovers_amount_positive CHECK (amount_minor > 0)');
        DB::statement('ALTER TABLE cash_handovers ADD CONSTRAINT cash_handovers_confirmed_or_cancelled CHECK (confirmed_at IS NULL OR cancelled_at IS NULL)');

        Schema::table('cash_counts', function (Blueprint $table) {
            $table->bigInteger('handed_over_minor')->default(0)->after('paid_out_minor');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('cash_counts', function (Blueprint $table) {
            $table->dropColumn('handed_over_minor');
        });

        Schema::dropIfExists('cash_handovers');
    }
};
