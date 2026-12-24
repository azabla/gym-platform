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
     * Reminders about an agreed part coming due, due today or late (ADR
     * 0077) are sent once each too, so a sent reminder may be about a part.
     * days_before_end is the days before its date: 3, 0 or -3.
     */
    public function up(): void
    {
        Schema::table('sent_pack_reminders', function (Blueprint $table) {
            $table->unsignedBigInteger('agreed_part_id')->nullable()->after('invoice_id');

            $table->unique(['agreed_part_id', 'type', 'days_before_end']);
            $table->foreign(['organization_id', 'agreed_part_id'])->references(['organization_id', 'id'])->on('agreed_parts')->cascadeOnDelete();
        });

        DB::statement('ALTER TABLE sent_pack_reminders DROP CONSTRAINT sent_pack_reminders_about_one_thing');
        DB::statement('ALTER TABLE sent_pack_reminders ADD CONSTRAINT sent_pack_reminders_about_one_thing CHECK (num_nonnulls(training_pack_id, class_pass_id, invoice_id, agreed_part_id) = 1)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('sent_pack_reminders')->whereNotNull('agreed_part_id')->delete();
        DB::statement('ALTER TABLE sent_pack_reminders DROP CONSTRAINT sent_pack_reminders_about_one_thing');
        DB::statement('ALTER TABLE sent_pack_reminders ADD CONSTRAINT sent_pack_reminders_about_one_thing CHECK (num_nonnulls(training_pack_id, class_pass_id, invoice_id) = 1)');

        Schema::table('sent_pack_reminders', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'agreed_part_id']);
            $table->dropUnique(['agreed_part_id', 'type', 'days_before_end']);
            $table->dropColumn('agreed_part_id');
        });
    }
};
