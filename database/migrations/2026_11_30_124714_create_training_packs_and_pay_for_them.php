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
     * A training pack is a training package sold to a member, with the trainer
     * who trains them (ADR 0052). It keeps its own sessions, price and days, so
     * a change to the package never changes a pack already sold.
     *
     * Payments now pay for a membership or a training pack, exactly one, and
     * name the member who paid, filled in from the membership for payments
     * already taken.
     */
    public function up(): void
    {
        Schema::create('training_packs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('member_id');
            $table->foreignId('training_package_id');
            $table->foreignId('trainer_staff_id');
            $table->foreignId('branch_id');
            $table->smallInteger('sessions_count');
            $table->bigInteger('price_minor');
            $table->char('currency', 3);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->foreignId('sold_by_staff_id');
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignId('cancelled_by_staff_id')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'member_id']);
            $table->index(['organization_id', 'trainer_staff_id']);

            $table->foreign(['organization_id', 'member_id'])->references(['organization_id', 'id'])->on('members')->restrictOnDelete();
            $table->foreign(['organization_id', 'training_package_id'])->references(['organization_id', 'id'])->on('training_packages')->restrictOnDelete();
            $table->foreign(['organization_id', 'trainer_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'branch_id'])->references(['organization_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['organization_id', 'sold_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'cancelled_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE training_packs ADD CONSTRAINT training_packs_sessions_positive CHECK (sessions_count > 0)');
        DB::statement('ALTER TABLE training_packs ADD CONSTRAINT training_packs_price_not_negative CHECK (price_minor >= 0)');
        DB::statement('ALTER TABLE training_packs ADD CONSTRAINT training_packs_dates_in_order CHECK (ends_on >= starts_on)');
        DB::statement('ALTER TABLE training_packs ADD CONSTRAINT training_packs_cancel_complete CHECK ((cancelled_at IS NULL) = (cancelled_by_staff_id IS NULL) AND (cancelled_at IS NULL) = (cancel_reason IS NULL))');

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('membership_id')->nullable()->change();
            $table->foreignId('training_pack_id')->nullable()->after('membership_id');
            $table->foreignId('member_id')->nullable()->after('training_pack_id');

            $table->index(['organization_id', 'training_pack_id']);
            $table->index(['organization_id', 'member_id']);

            $table->foreign(['organization_id', 'training_pack_id'])->references(['organization_id', 'id'])->on('training_packs')->restrictOnDelete();
            $table->foreign(['organization_id', 'member_id'])->references(['organization_id', 'id'])->on('members')->restrictOnDelete();
        });

        DB::statement('UPDATE payments SET member_id = memberships.member_id FROM memberships WHERE memberships.id = payments.membership_id');
        DB::statement('ALTER TABLE payments ALTER COLUMN member_id SET NOT NULL');
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_pay_for_one_thing CHECK ((membership_id IS NULL) <> (training_pack_id IS NULL))');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DELETE FROM payments WHERE training_pack_id IS NOT NULL');
        DB::statement('ALTER TABLE payments DROP CONSTRAINT payments_pay_for_one_thing');

        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'training_pack_id']);
            $table->dropForeign(['organization_id', 'member_id']);
            $table->dropIndex(['organization_id', 'training_pack_id']);
            $table->dropIndex(['organization_id', 'member_id']);
            $table->dropColumn(['training_pack_id', 'member_id']);
            $table->foreignId('membership_id')->nullable(false)->change();
        });

        Schema::dropIfExists('training_packs');
    }
};
