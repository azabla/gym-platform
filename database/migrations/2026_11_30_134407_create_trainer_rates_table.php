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
     * What each trainer earns for a session they give (ADR 0052): a percentage
     * of the session's share of the training's price, or a fixed amount per
     * session. One rate a trainer, changed in place: what a session earned is
     * fixed on it when it is marked done or no-show, so a new rate never
     * changes past months.
     */
    public function up(): void
    {
        Schema::create('trainer_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('trainer_staff_id');
            $table->string('kind', 20);
            $table->smallInteger('percent')->nullable();
            $table->bigInteger('amount_minor')->nullable();
            $table->char('currency', 3)->nullable();
            $table->foreignId('set_by_staff_id')->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'trainer_staff_id']);

            $table->foreign(['organization_id', 'trainer_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'set_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement("ALTER TABLE trainer_rates ADD CONSTRAINT trainer_rates_one_kind CHECK ((kind = 'percent' AND percent BETWEEN 0 AND 100 AND amount_minor IS NULL) OR (kind = 'per_session' AND percent IS NULL AND amount_minor >= 0 AND currency IS NOT NULL))");

        Schema::table('training_sessions', function (Blueprint $table) {
            $table->bigInteger('earned_minor')->nullable()->after('marked_by_staff_id');
            $table->char('currency', 3)->nullable()->after('earned_minor');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('training_sessions', function (Blueprint $table) {
            $table->dropColumn(['earned_minor', 'currency']);
        });

        Schema::dropIfExists('trainer_rates');
    }
};
