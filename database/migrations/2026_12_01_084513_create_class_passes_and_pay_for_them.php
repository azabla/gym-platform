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
     * A class pass is a class pass type sold to a member at a branch (ADR
     * 0057). It keeps its own classes, price and days, so a change to the
     * type's price or length never changes a pass already sold.
     *
     * Payments now pay for a membership, a training pack or a class pass,
     * exactly one.
     */
    public function up(): void
    {
        Schema::create('class_passes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('member_id');
            $table->foreignId('class_pass_type_id');
            $table->foreignId('branch_id');
            $table->smallInteger('classes_count');
            $table->bigInteger('price_minor');
            $table->char('currency', 3);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->foreignId('sold_by_staff_id')->nullable();
            $table->boolean('sold_in_app')->default(false);
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignId('cancelled_by_staff_id')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'member_id']);

            $table->foreign(['organization_id', 'member_id'])->references(['organization_id', 'id'])->on('members')->restrictOnDelete();
            $table->foreign(['organization_id', 'class_pass_type_id'])->references(['organization_id', 'id'])->on('class_pass_types')->restrictOnDelete();
            $table->foreign(['organization_id', 'branch_id'])->references(['organization_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['organization_id', 'sold_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'cancelled_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE class_passes ADD CONSTRAINT class_passes_classes_positive CHECK (classes_count > 0)');
        DB::statement('ALTER TABLE class_passes ADD CONSTRAINT class_passes_price_not_negative CHECK (price_minor >= 0)');
        DB::statement('ALTER TABLE class_passes ADD CONSTRAINT class_passes_dates_in_order CHECK (ends_on >= starts_on)');
        DB::statement('ALTER TABLE class_passes ADD CONSTRAINT class_passes_sold_by_someone CHECK (sold_in_app OR sold_by_staff_id IS NOT NULL)');
        DB::statement('ALTER TABLE class_passes ADD CONSTRAINT class_passes_cancel_complete CHECK ((cancelled_at IS NULL) = (cancelled_by_staff_id IS NULL) AND (cancelled_at IS NULL) = (cancel_reason IS NULL))');

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('class_pass_id')->nullable()->after('training_pack_id');

            $table->index(['organization_id', 'class_pass_id']);

            $table->foreign(['organization_id', 'class_pass_id'])->references(['organization_id', 'id'])->on('class_passes')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE payments DROP CONSTRAINT payments_pay_for_one_thing');
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_pay_for_one_thing CHECK (num_nonnulls(membership_id, training_pack_id, class_pass_id) = 1)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DELETE FROM payments WHERE class_pass_id IS NOT NULL');
        DB::statement('ALTER TABLE payments DROP CONSTRAINT payments_pay_for_one_thing');
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_pay_for_one_thing CHECK ((membership_id IS NULL) <> (training_pack_id IS NULL))');

        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'class_pass_id']);
            $table->dropIndex(['organization_id', 'class_pass_id']);
            $table->dropColumn('class_pass_id');
        });

        Schema::dropIfExists('class_passes');
    }
};
