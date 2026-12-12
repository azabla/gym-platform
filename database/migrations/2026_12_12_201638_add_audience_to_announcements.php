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
     * An announcement may go to a saved audience instead of a branch (ADR
     * 0065), worked out when it goes; then it has no branch.
     */
    public function up(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->foreignId('audience_id')->nullable()->after('branch_id');

            $table->foreign(['organization_id', 'audience_id'])
                ->references(['organization_id', 'id'])->on('audiences')
                ->restrictOnDelete();
        });

        DB::statement('ALTER TABLE announcements ADD CONSTRAINT announcements_branch_or_audience CHECK (audience_id IS NULL OR branch_id IS NULL)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE announcements DROP CONSTRAINT announcements_branch_or_audience');

        Schema::table('announcements', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'audience_id']);
            $table->dropColumn('audience_id');
        });
    }
};
