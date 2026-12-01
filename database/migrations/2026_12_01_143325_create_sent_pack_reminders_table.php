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
     * The reminders sent about a training pack or a class pass running low,
     * used up or ending soon (ADR 0059), one row each, so each goes once
     * however often the reminders run. days_before_end is 0 but for the
     * "ending" reminders.
     */
    public function up(): void
    {
        Schema::create('sent_pack_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('training_pack_id')->nullable();
            $table->unsignedBigInteger('class_pass_id')->nullable();
            $table->string('type', 40);
            $table->smallInteger('days_before_end')->default(0);
            $table->timestampTz('sent_at');

            $table->unique(['training_pack_id', 'type', 'days_before_end']);
            $table->unique(['class_pass_id', 'type', 'days_before_end']);

            $table->foreign(['organization_id', 'training_pack_id'])->references(['organization_id', 'id'])->on('training_packs')->cascadeOnDelete();
            $table->foreign(['organization_id', 'class_pass_id'])->references(['organization_id', 'id'])->on('class_passes')->cascadeOnDelete();
        });

        DB::statement('ALTER TABLE sent_pack_reminders ADD CONSTRAINT sent_pack_reminders_about_one_thing CHECK (num_nonnulls(training_pack_id, class_pass_id) = 1)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sent_pack_reminders');
    }
};
