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
     * What the gym sells at the desk (ADR 0073), such as water or a protein
     * bar: a name, a price, what it cost the gym if known, and the level at
     * or under which its stock at a branch is running low. Archiving is a
     * soft delete; sales keep their own lines.
     */
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->bigInteger('price_minor');
            $table->bigInteger('cost_minor')->nullable();
            $table->char('currency', 3);
            $table->unsignedInteger('low_stock_at')->default(0);
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'name']);
        });

        DB::statement('ALTER TABLE products ADD CONSTRAINT products_price_positive CHECK (price_minor > 0)');
        DB::statement('ALTER TABLE products ADD CONSTRAINT products_cost_not_negative CHECK (cost_minor IS NULL OR cost_minor >= 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
