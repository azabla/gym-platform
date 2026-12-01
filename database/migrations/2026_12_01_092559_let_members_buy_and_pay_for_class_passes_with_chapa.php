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
     * Members buy class passes in the app and pay what they owe on them
     * through Chapa (ADR 0057). A payment link now pays for a membership or
     * plan, for training, or for a class pass: what is owed on one, or a pass
     * type to buy, its pass created once Chapa confirms the payment. A member
     * still has one open purchase at a time, and a pass one open link.
     */
    public function up(): void
    {
        Schema::table('payment_links', function (Blueprint $table) {
            $table->foreignId('class_pass_id')->nullable()->after('trainer_staff_id');
            $table->foreignId('class_pass_type_id')->nullable()->after('class_pass_id');

            $table->index(['organization_id', 'class_pass_id']);

            $table->foreign(['organization_id', 'class_pass_id'])->references(['organization_id', 'id'])->on('class_passes')->restrictOnDelete();
            $table->foreign(['organization_id', 'class_pass_type_id'])->references(['organization_id', 'id'])->on('class_pass_types')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE payment_links DROP CONSTRAINT payment_links_for_one_thing');
        DB::statement('ALTER TABLE payment_links ADD CONSTRAINT payment_links_for_one_thing CHECK ((membership_id IS NOT NULL OR plan_id IS NOT NULL)::int + (training_pack_id IS NOT NULL OR training_package_id IS NOT NULL)::int + (class_pass_id IS NOT NULL OR class_pass_type_id IS NOT NULL)::int = 1)');
        DB::statement("ALTER TABLE payment_links ADD CONSTRAINT payment_links_paid_class_pass_has_its_pass CHECK (class_pass_type_id IS NULL OR status <> 'paid' OR class_pass_id IS NOT NULL)");
        DB::statement("CREATE UNIQUE INDEX payment_links_one_pending_per_class_pass ON payment_links (class_pass_id) WHERE status = 'pending' AND class_pass_type_id IS NULL");
        DB::statement('DROP INDEX payment_links_one_pending_purchase_per_member');
        DB::statement("CREATE UNIQUE INDEX payment_links_one_pending_purchase_per_member ON payment_links (member_id) WHERE status = 'pending' AND (plan_id IS NOT NULL OR training_package_id IS NOT NULL OR class_pass_type_id IS NOT NULL)");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DELETE FROM payment_links WHERE class_pass_id IS NOT NULL OR class_pass_type_id IS NOT NULL');
        DB::statement('DROP INDEX payment_links_one_pending_purchase_per_member');
        DB::statement("CREATE UNIQUE INDEX payment_links_one_pending_purchase_per_member ON payment_links (member_id) WHERE status = 'pending' AND (plan_id IS NOT NULL OR training_package_id IS NOT NULL)");
        DB::statement('DROP INDEX payment_links_one_pending_per_class_pass');
        DB::statement('ALTER TABLE payment_links DROP CONSTRAINT payment_links_paid_class_pass_has_its_pass');
        DB::statement('ALTER TABLE payment_links DROP CONSTRAINT payment_links_for_one_thing');
        DB::statement('ALTER TABLE payment_links ADD CONSTRAINT payment_links_for_one_thing CHECK ((membership_id IS NOT NULL OR plan_id IS NOT NULL) <> (training_pack_id IS NOT NULL OR training_package_id IS NOT NULL))');

        Schema::table('payment_links', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'class_pass_id']);
            $table->dropForeign(['organization_id', 'class_pass_type_id']);
            $table->dropIndex(['organization_id', 'class_pass_id']);
            $table->dropColumn(['class_pass_id', 'class_pass_type_id']);
        });
    }
};
