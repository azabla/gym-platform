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
     * The extras a gym is charged for on an invoice (ADR 0083), a line each,
     * as they were when it was issued: what it is, how many months of the
     * invoice, at what price, and the last day that pays for.
     */
    public function up(): void
    {
        Schema::create('gym_invoice_extras', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('gym_invoice_id');
            $table->unsignedBigInteger('gym_extra_id');
            $table->string('feature', 40)->nullable();
            $table->string('limit', 20)->nullable();
            $table->unsignedInteger('how_many')->nullable();
            $table->smallInteger('months');
            $table->bigInteger('monthly_price_minor');
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->date('paid_until');
            $table->timestampsTz();

            $table->foreign(['organization_id', 'gym_invoice_id'])->references(['organization_id', 'id'])->on('gym_invoices')->restrictOnDelete();
            $table->foreign(['organization_id', 'gym_extra_id'])->references(['organization_id', 'id'])->on('gym_extras')->restrictOnDelete();
            $table->unique(['gym_invoice_id', 'gym_extra_id']);
            $table->index('gym_extra_id');
        });

        DB::statement('ALTER TABLE gym_invoice_extras ADD CONSTRAINT gym_invoice_extras_amounts CHECK (months BETWEEN 1 AND 12 AND monthly_price_minor > 0 AND amount_minor = monthly_price_minor * months)');
        DB::statement('ALTER TABLE gym_invoice_extras ADD CONSTRAINT gym_invoice_extras_one_thing CHECK ((feature IS NULL) <> ("limit" IS NULL) AND ("limit" IS NULL) = (how_many IS NULL))');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('gym_invoice_extras');
    }
};
