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
     * What the platform gives one gym on top of its plan (ADR 0083): a
     * feature the plan lacks, or so many more members, branches or staff,
     * until a day or with no end, free or for a price a month. One ended
     * early ends on the day before, or on the last day it was invoiced for.
     */
    public function up(): void
    {
        Schema::create('gym_extras', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('feature', 40)->nullable();
            $table->string('limit', 20)->nullable();
            $table->unsignedInteger('how_many')->nullable();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->bigInteger('monthly_price_minor')->default(0);
            $table->char('currency', 3)->default('ETB');
            $table->text('reason');
            $table->foreignId('given_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('ending_reminder_sent_at')->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
        });

        DB::statement('ALTER TABLE gym_extras ADD CONSTRAINT gym_extras_one_thing CHECK ((feature IS NULL) <> ("limit" IS NULL) AND ("limit" IS NULL) = (how_many IS NULL))');
        DB::statement('ALTER TABLE gym_extras ADD CONSTRAINT gym_extras_amounts CHECK (monthly_price_minor >= 0 AND (how_many IS NULL OR how_many > 0))');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('gym_extras');
    }
};
