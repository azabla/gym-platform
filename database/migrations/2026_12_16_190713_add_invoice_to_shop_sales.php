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
     * A member may take shop products now and pay later (ADR 0073): the sale
     * raises an invoice with the same lines and points at it. Only a
     * member's sale may.
     */
    public function up(): void
    {
        Schema::table('shop_sales', function (Blueprint $table) {
            $table->unsignedBigInteger('invoice_id')->nullable()->after('member_id');
            $table->unique(['organization_id', 'invoice_id']);
            $table->foreign(['organization_id', 'invoice_id'])->references(['organization_id', 'id'])->on('invoices')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE shop_sales ADD CONSTRAINT shop_sales_invoice_for_a_member CHECK (invoice_id IS NULL OR member_id IS NOT NULL)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE shop_sales DROP CONSTRAINT shop_sales_invoice_for_a_member');

        Schema::table('shop_sales', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'invoice_id']);
            $table->dropUnique(['organization_id', 'invoice_id']);
            $table->dropColumn('invoice_id');
        });
    }
};
