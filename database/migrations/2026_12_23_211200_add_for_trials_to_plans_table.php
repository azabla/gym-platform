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
     * A plan for free trials (ADR 0075), such as "Trial day": given to a
     * lead through Start trial, never sold, so it is always free.
     */
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->boolean('for_trials')->default(false)->after('sold_to_walk_ins');
        });

        DB::statement('ALTER TABLE plans ADD CONSTRAINT plans_trials_free CHECK (NOT for_trials OR (price_minor = 0 AND NOT sold_to_walk_ins))');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE plans DROP CONSTRAINT plans_trials_free');

        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn('for_trials');
        });
    }
};
