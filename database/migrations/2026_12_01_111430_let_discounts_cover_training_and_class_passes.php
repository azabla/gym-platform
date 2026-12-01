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
     * Discounts on training and class passes (ADR 0058). A promo code covers
     * plans (as before, all or those in plan_promo_code, or none), training
     * packages and class passes, each none, all or chosen; existing codes stay
     * plans only. A discount group applies to memberships, training and class
     * passes as it is ticked; existing groups stay memberships only.
     *
     * Training packs and class passes keep, like memberships, the list price
     * on the day of sale, what the member pays, and a reason exactly when it
     * is less, with the code or group that gave it.
     */
    public function up(): void
    {
        Schema::table('promo_codes', function (Blueprint $table) {
            $table->boolean('covers_plans')->default(true)->after('available_for_all_plans');
            $table->string('training_cover', 10)->default('none')->after('covers_plans');
            $table->string('class_passes_cover', 10)->default('none')->after('training_cover');
        });

        DB::statement("ALTER TABLE promo_codes ADD CONSTRAINT promo_codes_training_cover_known CHECK (training_cover IN ('none', 'all', 'chosen'))");
        DB::statement("ALTER TABLE promo_codes ADD CONSTRAINT promo_codes_class_passes_cover_known CHECK (class_passes_cover IN ('none', 'all', 'chosen'))");

        Schema::create('promo_code_training_package', function (Blueprint $table) {
            $table->foreignId('organization_id');
            $table->foreignId('promo_code_id');
            $table->foreignId('training_package_id');

            $table->primary(['promo_code_id', 'training_package_id']);
            $table->index(['organization_id', 'training_package_id']);

            $table->foreign(['organization_id', 'promo_code_id'])->references(['organization_id', 'id'])->on('promo_codes')->cascadeOnDelete();
            $table->foreign(['organization_id', 'training_package_id'])->references(['organization_id', 'id'])->on('training_packages')->cascadeOnDelete();
        });

        Schema::create('class_pass_type_promo_code', function (Blueprint $table) {
            $table->foreignId('organization_id');
            $table->foreignId('promo_code_id');
            $table->foreignId('class_pass_type_id');

            $table->primary(['promo_code_id', 'class_pass_type_id']);
            $table->index(['organization_id', 'class_pass_type_id']);

            $table->foreign(['organization_id', 'promo_code_id'])->references(['organization_id', 'id'])->on('promo_codes')->cascadeOnDelete();
            $table->foreign(['organization_id', 'class_pass_type_id'])->references(['organization_id', 'id'])->on('class_pass_types')->cascadeOnDelete();
        });

        Schema::table('discount_groups', function (Blueprint $table) {
            $table->boolean('applies_to_memberships')->default(true)->after('discount');
            $table->boolean('applies_to_training')->default(false)->after('applies_to_memberships');
            $table->boolean('applies_to_class_passes')->default(false)->after('applies_to_training');
        });

        Schema::table('training_packs', function (Blueprint $table) {
            $table->bigInteger('list_price_minor')->nullable()->after('price_minor');
            $table->string('discount_reason', 500)->nullable()->after('list_price_minor');
            $table->foreignId('promo_code_id')->nullable()->after('discount_reason');
            $table->foreignId('discount_group_id')->nullable()->after('promo_code_id');

            $table->index(['organization_id', 'promo_code_id']);

            $table->foreign(['organization_id', 'promo_code_id'])->references(['organization_id', 'id'])->on('promo_codes')->restrictOnDelete();
            $table->foreign(['organization_id', 'discount_group_id'])->references(['organization_id', 'id'])->on('discount_groups')->restrictOnDelete();
        });

        DB::statement('UPDATE training_packs SET list_price_minor = price_minor');
        DB::statement('ALTER TABLE training_packs ALTER COLUMN list_price_minor SET NOT NULL');
        DB::statement('ALTER TABLE training_packs ADD CONSTRAINT training_packs_price_not_above_list_price CHECK (price_minor <= list_price_minor)');
        DB::statement('ALTER TABLE training_packs ADD CONSTRAINT training_packs_discount_has_reason CHECK ((price_minor < list_price_minor) = (discount_reason IS NOT NULL))');
        DB::statement('ALTER TABLE training_packs ADD CONSTRAINT training_packs_one_discount_source CHECK (promo_code_id IS NULL OR discount_group_id IS NULL)');

        Schema::table('class_passes', function (Blueprint $table) {
            $table->bigInteger('list_price_minor')->nullable()->after('price_minor');
            $table->string('discount_reason', 500)->nullable()->after('list_price_minor');
            $table->foreignId('promo_code_id')->nullable()->after('discount_reason');
            $table->foreignId('discount_group_id')->nullable()->after('promo_code_id');

            $table->index(['organization_id', 'promo_code_id']);

            $table->foreign(['organization_id', 'promo_code_id'])->references(['organization_id', 'id'])->on('promo_codes')->restrictOnDelete();
            $table->foreign(['organization_id', 'discount_group_id'])->references(['organization_id', 'id'])->on('discount_groups')->restrictOnDelete();
        });

        DB::statement('UPDATE class_passes SET list_price_minor = price_minor');
        DB::statement('ALTER TABLE class_passes ALTER COLUMN list_price_minor SET NOT NULL');
        DB::statement('ALTER TABLE class_passes ADD CONSTRAINT class_passes_price_not_above_list_price CHECK (price_minor <= list_price_minor)');
        DB::statement('ALTER TABLE class_passes ADD CONSTRAINT class_passes_discount_has_reason CHECK ((price_minor < list_price_minor) = (discount_reason IS NOT NULL))');
        DB::statement('ALTER TABLE class_passes ADD CONSTRAINT class_passes_one_discount_source CHECK (promo_code_id IS NULL OR discount_group_id IS NULL)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['training_packs', 'class_passes'] as $sold) {
            DB::statement("ALTER TABLE {$sold} DROP CONSTRAINT {$sold}_one_discount_source");
            DB::statement("ALTER TABLE {$sold} DROP CONSTRAINT {$sold}_discount_has_reason");
            DB::statement("ALTER TABLE {$sold} DROP CONSTRAINT {$sold}_price_not_above_list_price");

            Schema::table($sold, function (Blueprint $table) {
                $table->dropForeign(['organization_id', 'promo_code_id']);
                $table->dropForeign(['organization_id', 'discount_group_id']);
                $table->dropIndex(['organization_id', 'promo_code_id']);
                $table->dropColumn(['list_price_minor', 'discount_reason', 'promo_code_id', 'discount_group_id']);
            });
        }

        Schema::table('discount_groups', function (Blueprint $table) {
            $table->dropColumn(['applies_to_memberships', 'applies_to_training', 'applies_to_class_passes']);
        });

        Schema::dropIfExists('class_pass_type_promo_code');
        Schema::dropIfExists('promo_code_training_package');

        DB::statement('ALTER TABLE promo_codes DROP CONSTRAINT promo_codes_class_passes_cover_known');
        DB::statement('ALTER TABLE promo_codes DROP CONSTRAINT promo_codes_training_cover_known');

        Schema::table('promo_codes', function (Blueprint $table) {
            $table->dropColumn(['covers_plans', 'training_cover', 'class_passes_cover']);
        });
    }
};
