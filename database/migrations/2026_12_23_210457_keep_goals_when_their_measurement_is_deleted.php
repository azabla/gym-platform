<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Deleting the measurement that reached a goal clears only the goal's
     * link to it (ADR 0074). The link is on (organization_id, id), and a
     * plain SET NULL would clear the goal's gym too, which can't be null.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE progress_goals DROP CONSTRAINT progress_goals_organization_id_reached_by_measurement_id_foreign');
        DB::statement('ALTER TABLE progress_goals ADD CONSTRAINT progress_goals_organization_id_reached_by_measurement_id_foreign FOREIGN KEY (organization_id, reached_by_measurement_id) REFERENCES measurements (organization_id, id) ON DELETE SET NULL (reached_by_measurement_id)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE progress_goals DROP CONSTRAINT progress_goals_organization_id_reached_by_measurement_id_foreign');
        DB::statement('ALTER TABLE progress_goals ADD CONSTRAINT progress_goals_organization_id_reached_by_measurement_id_foreign FOREIGN KEY (organization_id, reached_by_measurement_id) REFERENCES measurements (organization_id, id) ON DELETE SET NULL');
    }
};
