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
     * The personal training a gym sells (ADR 0052): a number of sessions with
     * a trainer, at a price, to be used within so many days, such as "10
     * sessions in 60 days, 6,000 ETB". Like plans, names are unique within a
     * gym ignoring capitals, archived packages free theirs, and a package is
     * sold at every branch or only at those in branch_training_package.
     */
    public function up(): void
    {
        Schema::create('training_packages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->smallInteger('sessions_count');
            $table->smallInteger('valid_days');
            $table->bigInteger('price_minor');
            $table->char('currency', 3);
            $table->boolean('available_at_all_branches')->default(true);
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->unique(['organization_id', 'id']);
        });

        DB::statement('CREATE UNIQUE INDEX training_packages_organization_id_name_unique ON training_packages (organization_id, lower(name)) WHERE deleted_at IS NULL');
        DB::statement('ALTER TABLE training_packages ADD CONSTRAINT training_packages_price_not_negative CHECK (price_minor >= 0)');
        DB::statement('ALTER TABLE training_packages ADD CONSTRAINT training_packages_sessions_positive CHECK (sessions_count > 0)');
        DB::statement('ALTER TABLE training_packages ADD CONSTRAINT training_packages_valid_days_positive CHECK (valid_days > 0)');

        Schema::create('branch_training_package', function (Blueprint $table) {
            $table->foreignId('organization_id');
            $table->foreignId('branch_id');
            $table->foreignId('training_package_id');

            $table->primary(['training_package_id', 'branch_id']);
            $table->index(['organization_id', 'branch_id']);

            $table->foreign(['organization_id', 'branch_id'])
                ->references(['organization_id', 'id'])->on('branches')
                ->cascadeOnDelete();
            $table->foreign(['organization_id', 'training_package_id'])
                ->references(['organization_id', 'id'])->on('training_packages')
                ->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('branch_training_package');
        Schema::dropIfExists('training_packages');
    }
};
