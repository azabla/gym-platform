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
     * Reminders about an invoice coming due, due today or overdue (ADR 0072)
     * are sent once each too, so a sent reminder may be about an invoice.
     * days_before_end is the days before the due date: 3, 0 or -3.
     */
    public function up(): void
    {
        Schema::table('sent_pack_reminders', function (Blueprint $table) {
            $table->unsignedBigInteger('invoice_id')->nullable()->after('class_pass_id');

            $table->unique(['invoice_id', 'type', 'days_before_end']);
            $table->foreign(['organization_id', 'invoice_id'])->references(['organization_id', 'id'])->on('invoices')->cascadeOnDelete();
        });

        DB::statement('ALTER TABLE sent_pack_reminders DROP CONSTRAINT sent_pack_reminders_about_one_thing');
        DB::statement('ALTER TABLE sent_pack_reminders ADD CONSTRAINT sent_pack_reminders_about_one_thing CHECK (num_nonnulls(training_pack_id, class_pass_id, invoice_id) = 1)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('sent_pack_reminders')->whereNotNull('invoice_id')->delete();
        DB::statement('ALTER TABLE sent_pack_reminders DROP CONSTRAINT sent_pack_reminders_about_one_thing');
        DB::statement('ALTER TABLE sent_pack_reminders ADD CONSTRAINT sent_pack_reminders_about_one_thing CHECK (num_nonnulls(training_pack_id, class_pass_id) = 1)');

        Schema::table('sent_pack_reminders', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'invoice_id']);
            $table->dropUnique(['invoice_id', 'type', 'days_before_end']);
            $table->dropColumn('invoice_id');
        });
    }
};
