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
     * Members buy training in the app and pay what they owe on it through
     * Chapa (ADR 0053). A payment link now pays for a membership or plan, or
     * for training: what is owed on a training pack, or a training package to
     * buy with the trainer the member chose, its pack created once Chapa
     * confirms the payment. A member has one open purchase at a time, a plan
     * or training, and a pack one open link. Training bought in the app has
     * no staff seller, like a membership bought in the app.
     */
    public function up(): void
    {
        Schema::table('payment_links', function (Blueprint $table) {
            $table->foreignId('training_pack_id')->nullable()->after('plan_id');
            $table->foreignId('training_package_id')->nullable()->after('training_pack_id');
            $table->foreignId('trainer_staff_id')->nullable()->after('training_package_id');

            $table->index(['organization_id', 'training_pack_id']);

            $table->foreign(['organization_id', 'training_pack_id'])->references(['organization_id', 'id'])->on('training_packs')->restrictOnDelete();
            $table->foreign(['organization_id', 'training_package_id'])->references(['organization_id', 'id'])->on('training_packages')->restrictOnDelete();
            $table->foreign(['organization_id', 'trainer_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE payment_links DROP CONSTRAINT payment_links_for_a_membership_or_a_plan');
        DB::statement('ALTER TABLE payment_links ADD CONSTRAINT payment_links_for_one_thing CHECK ((membership_id IS NOT NULL OR plan_id IS NOT NULL) <> (training_pack_id IS NOT NULL OR training_package_id IS NOT NULL))');
        DB::statement('ALTER TABLE payment_links ADD CONSTRAINT payment_links_training_bought_with_a_trainer CHECK ((training_package_id IS NULL) = (trainer_staff_id IS NULL))');
        DB::statement("ALTER TABLE payment_links ADD CONSTRAINT payment_links_paid_training_has_its_pack CHECK (training_package_id IS NULL OR status <> 'paid' OR training_pack_id IS NOT NULL)");
        DB::statement("CREATE UNIQUE INDEX payment_links_one_pending_per_training_pack ON payment_links (training_pack_id) WHERE status = 'pending' AND training_package_id IS NULL");
        DB::statement('DROP INDEX payment_links_one_pending_purchase_per_member');
        DB::statement("CREATE UNIQUE INDEX payment_links_one_pending_purchase_per_member ON payment_links (member_id) WHERE status = 'pending' AND (plan_id IS NOT NULL OR training_package_id IS NOT NULL)");

        Schema::table('training_packs', function (Blueprint $table) {
            $table->foreignId('sold_by_staff_id')->nullable()->change();
            $table->boolean('sold_in_app')->default(false)->after('sold_by_staff_id');
        });

        DB::statement('ALTER TABLE training_packs ADD CONSTRAINT training_packs_sold_by_staff_or_in_app CHECK ((sold_by_staff_id IS NULL) = sold_in_app)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DELETE FROM payment_links WHERE training_pack_id IS NOT NULL OR training_package_id IS NOT NULL');
        DB::statement('ALTER TABLE training_packs DROP CONSTRAINT training_packs_sold_by_staff_or_in_app');

        Schema::table('training_packs', function (Blueprint $table) {
            $table->dropColumn('sold_in_app');
        });

        DB::statement('DROP INDEX payment_links_one_pending_purchase_per_member');
        DB::statement("CREATE UNIQUE INDEX payment_links_one_pending_purchase_per_member ON payment_links (member_id) WHERE status = 'pending' AND plan_id IS NOT NULL");
        DB::statement('DROP INDEX payment_links_one_pending_per_training_pack');
        DB::statement('ALTER TABLE payment_links DROP CONSTRAINT payment_links_paid_training_has_its_pack');
        DB::statement('ALTER TABLE payment_links DROP CONSTRAINT payment_links_training_bought_with_a_trainer');
        DB::statement('ALTER TABLE payment_links DROP CONSTRAINT payment_links_for_one_thing');
        DB::statement('ALTER TABLE payment_links ADD CONSTRAINT payment_links_for_a_membership_or_a_plan CHECK (membership_id IS NOT NULL OR plan_id IS NOT NULL)');

        Schema::table('payment_links', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'training_pack_id']);
            $table->dropForeign(['organization_id', 'training_package_id']);
            $table->dropForeign(['organization_id', 'trainer_staff_id']);
            $table->dropIndex(['organization_id', 'training_pack_id']);
            $table->dropColumn(['training_pack_id', 'training_package_id', 'trainer_staff_id']);
        });
    }
};
