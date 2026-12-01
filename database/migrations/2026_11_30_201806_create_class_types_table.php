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
     * The group classes a gym runs, such as Boxing or Yoga (ADR 0055). Members
     * take them through their plan: a class type is in every plan, or only in
     * the plans in class_type_plan. Names are unique within a gym ignoring
     * capitals; archived types free theirs.
     */
    public function up(): void
    {
        Schema::create('class_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->boolean('in_every_plan')->default(true);
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->unique(['organization_id', 'id']);
        });

        DB::statement('CREATE UNIQUE INDEX class_types_organization_id_name_unique ON class_types (organization_id, lower(name)) WHERE deleted_at IS NULL');

        Schema::create('class_type_plan', function (Blueprint $table) {
            $table->foreignId('organization_id');
            $table->foreignId('class_type_id');
            $table->foreignId('plan_id');

            $table->primary(['class_type_id', 'plan_id']);
            $table->index(['organization_id', 'plan_id']);

            $table->foreign(['organization_id', 'class_type_id'])->references(['organization_id', 'id'])->on('class_types')->cascadeOnDelete();
            $table->foreign(['organization_id', 'plan_id'])->references(['organization_id', 'id'])->on('plans')->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('class_type_plan');
        Schema::dropIfExists('class_types');
    }
};
