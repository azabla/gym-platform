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
     * Offers that repeat to a saved audience (ADR 0066): the offer's terms,
     * how long each run's codes last, when it repeats, and when it runs next.
     * Each run is a scheduled offer, made a day ahead (repeating_offer_id),
     * and each code knows the scheduled offer that gave it, so a member who
     * still holds a live code from a run is skipped by the next.
     */
    public function up(): void
    {
        Schema::create('repeating_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('created_by_staff_id');
            $table->foreignId('audience_id');
            $table->string('offer', 60);
            $table->string('discount', 20);
            $table->unsignedSmallInteger('valid_days');
            $table->boolean('covers_plans')->default(true);
            $table->boolean('covers_training')->default(true);
            $table->boolean('covers_class_passes')->default(true);
            $table->string('note', 200)->nullable();
            $table->string('frequency', 10);
            $table->unsignedTinyInteger('day');
            $table->string('time', 5);
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->timestampTz('next_run_at')->nullable();
            $table->timestampTz('stopped_at')->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'next_run_at']);

            $table->foreign(['organization_id', 'created_by_staff_id'])
                ->references(['organization_id', 'id'])->on('staff')
                ->restrictOnDelete();
            $table->foreign(['organization_id', 'audience_id'])
                ->references(['organization_id', 'id'])->on('audiences')
                ->restrictOnDelete();
        });

        DB::statement("ALTER TABLE repeating_offers ADD CONSTRAINT repeating_offers_frequency CHECK (frequency IN ('monthly', 'weekly'))");

        Schema::table('scheduled_offers', function (Blueprint $table) {
            $table->foreignId('repeating_offer_id')->nullable()->after('audience_id');

            $table->foreign(['organization_id', 'repeating_offer_id'])
                ->references(['organization_id', 'id'])->on('repeating_offers')
                ->restrictOnDelete();
        });

        Schema::table('promo_codes', function (Blueprint $table) {
            $table->foreignId('scheduled_offer_id')->nullable()->after('offer');

            $table->index(['organization_id', 'scheduled_offer_id']);
            $table->foreign(['organization_id', 'scheduled_offer_id'])
                ->references(['organization_id', 'id'])->on('scheduled_offers')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('promo_codes', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'scheduled_offer_id']);
            $table->dropIndex(['organization_id', 'scheduled_offer_id']);
            $table->dropColumn('scheduled_offer_id');
        });

        Schema::table('scheduled_offers', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'repeating_offer_id']);
            $table->dropColumn('repeating_offer_id');
        });

        Schema::dropIfExists('repeating_offers');
    }
};
