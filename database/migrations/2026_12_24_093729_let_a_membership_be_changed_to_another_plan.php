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
     * A membership changed to another plan names the one it was changed to,
     * and how much of its price was for the part the member didn't use, which
     * they no longer owe (ADR 0078). Its price stays as it was sold.
     */
    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->foreignId('changed_to_id')->nullable();
            $table->bigInteger('unused_minor')->nullable();

            $table->unique(['organization_id', 'changed_to_id']);
            $table->foreign(['organization_id', 'changed_to_id'])
                ->references(['organization_id', 'id'])->on('memberships');
        });

        DB::statement('ALTER TABLE memberships ADD CONSTRAINT memberships_change_complete CHECK ((changed_to_id IS NULL) = (unused_minor IS NULL))');
        DB::statement('ALTER TABLE memberships ADD CONSTRAINT memberships_unused_within_price CHECK (unused_minor IS NULL OR (unused_minor >= 0 AND unused_minor <= price_minor))');
        DB::statement('ALTER TABLE memberships ADD CONSTRAINT memberships_changed_to_another CHECK (changed_to_id <> id)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE memberships DROP CONSTRAINT memberships_changed_to_another');
        DB::statement('ALTER TABLE memberships DROP CONSTRAINT memberships_unused_within_price');
        DB::statement('ALTER TABLE memberships DROP CONSTRAINT memberships_change_complete');

        Schema::table('memberships', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'changed_to_id']);
            $table->dropUnique(['organization_id', 'changed_to_id']);
            $table->dropColumn(['changed_to_id', 'unused_minor']);
        });
    }
};
