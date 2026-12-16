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
     * Members pay what they owe on an invoice through Chapa (ADR 0071): a
     * payment link now pays for a membership or plan, for training, for a
     * class pass, or for an invoice, which has at most one open link.
     */
    public function up(): void
    {
        Schema::table('payment_links', function (Blueprint $table) {
            $table->foreignId('invoice_id')->nullable()->after('class_pass_type_id');

            $table->index(['organization_id', 'invoice_id']);

            $table->foreign(['organization_id', 'invoice_id'])->references(['organization_id', 'id'])->on('invoices')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE payment_links DROP CONSTRAINT payment_links_for_one_thing');
        DB::statement('ALTER TABLE payment_links ADD CONSTRAINT payment_links_for_one_thing CHECK ((membership_id IS NOT NULL OR plan_id IS NOT NULL)::int + (training_pack_id IS NOT NULL OR training_package_id IS NOT NULL)::int + (class_pass_id IS NOT NULL OR class_pass_type_id IS NOT NULL)::int + (invoice_id IS NOT NULL)::int = 1)');
        DB::statement("CREATE UNIQUE INDEX payment_links_one_pending_per_invoice ON payment_links (invoice_id) WHERE status = 'pending'");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DELETE FROM payment_links WHERE invoice_id IS NOT NULL');
        DB::statement('DROP INDEX payment_links_one_pending_per_invoice');
        DB::statement('ALTER TABLE payment_links DROP CONSTRAINT payment_links_for_one_thing');
        DB::statement('ALTER TABLE payment_links ADD CONSTRAINT payment_links_for_one_thing CHECK ((membership_id IS NOT NULL OR plan_id IS NOT NULL)::int + (training_pack_id IS NOT NULL OR training_package_id IS NOT NULL)::int + (class_pass_id IS NOT NULL OR class_pass_type_id IS NOT NULL)::int = 1)');

        Schema::table('payment_links', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'invoice_id']);
            $table->dropIndex(['organization_id', 'invoice_id']);
            $table->dropColumn('invoice_id');
        });
    }
};
