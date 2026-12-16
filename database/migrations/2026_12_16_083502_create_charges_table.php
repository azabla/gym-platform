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
     * The gym's price list of charges for invoices (ADR 0071), such as
     * "Locker for a month, 300 ETB": a name and a price. Archiving is a soft
     * delete; invoices keep the lines they were raised with.
     */
    public function up(): void
    {
        Schema::create('charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->bigInteger('price_minor');
            $table->char('currency', 3);
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'name']);
        });

        DB::statement('ALTER TABLE charges ADD CONSTRAINT charges_price_positive CHECK (price_minor > 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('charges');
    }
};
