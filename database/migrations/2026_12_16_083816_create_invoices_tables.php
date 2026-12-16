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
     * Invoices to members for anything besides plans, training and class
     * passes (ADR 0071): numbered per gym, each with lines picked from the
     * price list or typed, its total fixed when raised. Cancelled ones keep
     * who cancelled them and why. A payment now pays for a membership, a
     * training pack, a class pass or an invoice, exactly one.
     */
    public function up(): void
    {
        Schema::create('invoice_counters', function (Blueprint $table) {
            $table->foreignId('organization_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('last_number');
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('number');
            $table->unsignedBigInteger('member_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('issued_by_staff_id');
            $table->date('issued_on');
            $table->date('due_on')->nullable();
            $table->bigInteger('total_minor');
            $table->char('currency', 3);
            $table->string('note', 1000)->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by_staff_id')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->unique(['organization_id', 'number']);
            $table->index(['organization_id', 'member_id']);
            $table->foreign(['organization_id', 'member_id'])->references(['organization_id', 'id'])->on('members')->restrictOnDelete();
            $table->foreign(['organization_id', 'branch_id'])->references(['organization_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['organization_id', 'issued_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'cancelled_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_total_positive CHECK (total_minor > 0)');
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_due_after_issue CHECK (due_on IS NULL OR due_on >= issued_on)');
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_cancel_complete CHECK ((cancelled_at IS NULL) = (cancelled_by_staff_id IS NULL) AND (cancelled_at IS NULL) = (cancel_reason IS NULL))');

        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('invoice_id');
            $table->unsignedBigInteger('charge_id')->nullable();
            $table->string('description', 200);
            $table->unsignedSmallInteger('quantity');
            $table->bigInteger('unit_price_minor');
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);

            $table->index(['organization_id', 'invoice_id']);
            $table->foreign(['organization_id', 'invoice_id'])->references(['organization_id', 'id'])->on('invoices')->cascadeOnDelete();
            $table->foreign(['organization_id', 'charge_id'])->references(['organization_id', 'id'])->on('charges')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE invoice_lines ADD CONSTRAINT invoice_lines_quantity CHECK (quantity BETWEEN 1 AND 99)');
        DB::statement('ALTER TABLE invoice_lines ADD CONSTRAINT invoice_lines_amount CHECK (unit_price_minor > 0 AND amount_minor = unit_price_minor * quantity)');

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('invoice_id')->nullable()->after('class_pass_id');

            $table->index(['organization_id', 'invoice_id']);
            $table->foreign(['organization_id', 'invoice_id'])->references(['organization_id', 'id'])->on('invoices')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE payments DROP CONSTRAINT payments_pay_for_one_thing');
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_pay_for_one_thing CHECK (num_nonnulls(membership_id, training_pack_id, class_pass_id, invoice_id) = 1)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DELETE FROM payments WHERE invoice_id IS NOT NULL');
        DB::statement('ALTER TABLE payments DROP CONSTRAINT payments_pay_for_one_thing');
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_pay_for_one_thing CHECK (num_nonnulls(membership_id, training_pack_id, class_pass_id) = 1)');

        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'invoice_id']);
            $table->dropIndex(['organization_id', 'invoice_id']);
            $table->dropColumn('invoice_id');
        });

        Schema::dropIfExists('invoice_lines');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('invoice_counters');
    }
};
