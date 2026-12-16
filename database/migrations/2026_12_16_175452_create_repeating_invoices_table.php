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
     * An invoice raised to a member again and again (ADR 0072), monthly or
     * weekly, such as a locker for a month: its lines are kept as they were
     * set up, and each run is an ordinary invoice that knows its repeat
     * (repeating_invoice_id).
     */
    public function up(): void
    {
        Schema::create('repeating_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('member_id');
            $table->foreignId('branch_id');
            $table->foreignId('created_by_staff_id');
            $table->jsonb('lines');
            $table->unsignedBigInteger('total_minor');
            $table->char('currency', 3);
            $table->unsignedSmallInteger('due_after_days');
            $table->string('note', 500)->nullable();
            $table->string('frequency', 10);
            $table->unsignedTinyInteger('day');
            $table->string('time', 5);
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->timestampTz('next_run_at')->nullable();
            $table->timestampTz('stopped_at')->nullable();
            $table->string('stop_reason', 200)->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'next_run_at']);
            $table->index(['organization_id', 'member_id']);

            $table->foreign(['organization_id', 'member_id'])->references(['organization_id', 'id'])->on('members')->restrictOnDelete();
            $table->foreign(['organization_id', 'branch_id'])->references(['organization_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['organization_id', 'created_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement("ALTER TABLE repeating_invoices ADD CONSTRAINT repeating_invoices_frequency CHECK (frequency IN ('monthly', 'weekly'))");
        DB::statement('ALTER TABLE repeating_invoices ADD CONSTRAINT repeating_invoices_total_positive CHECK (total_minor > 0)');
        DB::statement('ALTER TABLE repeating_invoices ADD CONSTRAINT repeating_invoices_due_after CHECK (due_after_days <= 60)');

        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('repeating_invoice_id')->nullable()->after('member_id');

            $table->index(['organization_id', 'repeating_invoice_id']);
            $table->foreign(['organization_id', 'repeating_invoice_id'])->references(['organization_id', 'id'])->on('repeating_invoices')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'repeating_invoice_id']);
            $table->dropIndex(['organization_id', 'repeating_invoice_id']);
            $table->dropColumn('repeating_invoice_id');
        });

        Schema::dropIfExists('repeating_invoices');
    }
};
