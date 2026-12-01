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
     * The class passes a gym sells (ADR 0057): a number of group classes, to
     * be used within so many days, at a price, such as "10 classes in 60
     * days" or a one-class drop-in. A pass type covers every class type or
     * only those in class_pass_type_class_type, and is sold at every branch
     * or only at those in branch_class_pass_type. Names are unique within a
     * gym ignoring capitals; archived types free theirs.
     */
    public function up(): void
    {
        Schema::create('class_pass_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->smallInteger('classes_count');
            $table->smallInteger('valid_days');
            $table->bigInteger('price_minor');
            $table->char('currency', 3);
            $table->boolean('covers_every_class')->default(true);
            $table->boolean('available_at_all_branches')->default(true);
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->unique(['organization_id', 'id']);
        });

        DB::statement('CREATE UNIQUE INDEX class_pass_types_organization_id_name_unique ON class_pass_types (organization_id, lower(name)) WHERE deleted_at IS NULL');
        DB::statement('ALTER TABLE class_pass_types ADD CONSTRAINT class_pass_types_price_not_negative CHECK (price_minor >= 0)');
        DB::statement('ALTER TABLE class_pass_types ADD CONSTRAINT class_pass_types_classes_positive CHECK (classes_count > 0)');
        DB::statement('ALTER TABLE class_pass_types ADD CONSTRAINT class_pass_types_valid_days_positive CHECK (valid_days > 0)');

        Schema::create('class_pass_type_class_type', function (Blueprint $table) {
            $table->foreignId('organization_id');
            $table->foreignId('class_pass_type_id');
            $table->foreignId('class_type_id');

            $table->primary(['class_pass_type_id', 'class_type_id']);
            $table->index(['organization_id', 'class_type_id']);

            $table->foreign(['organization_id', 'class_pass_type_id'])->references(['organization_id', 'id'])->on('class_pass_types')->cascadeOnDelete();
            $table->foreign(['organization_id', 'class_type_id'])->references(['organization_id', 'id'])->on('class_types')->cascadeOnDelete();
        });

        Schema::create('branch_class_pass_type', function (Blueprint $table) {
            $table->foreignId('organization_id');
            $table->foreignId('branch_id');
            $table->foreignId('class_pass_type_id');

            $table->primary(['class_pass_type_id', 'branch_id']);
            $table->index(['organization_id', 'branch_id']);

            $table->foreign(['organization_id', 'branch_id'])->references(['organization_id', 'id'])->on('branches')->cascadeOnDelete();
            $table->foreign(['organization_id', 'class_pass_type_id'])->references(['organization_id', 'id'])->on('class_pass_types')->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('branch_class_pass_type');
        Schema::dropIfExists('class_pass_type_class_type');
        Schema::dropIfExists('class_pass_types');
    }
};
