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
     * Every change to a product's stock at a branch (ADR 0073): a delivery
     * in, a sale out, a voided sale back, or a count's difference. A
     * branch's level of a product is the sum of its changes, never stored
     * twice. A count keeps the number counted, and may change nothing.
     */
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('kind', 20);
            $table->integer('change');
            $table->integer('counted')->nullable();
            $table->unsignedBigInteger('staff_id')->nullable();
            $table->string('note', 200)->nullable();
            $table->timestampTz('moved_at');
            $table->timestampTz('created_at')->nullable();

            $table->index(['organization_id', 'product_id', 'branch_id']);
            $table->index(['organization_id', 'branch_id', 'moved_at']);

            $table->foreign(['organization_id', 'product_id'])->references(['organization_id', 'id'])->on('products')->restrictOnDelete();
            $table->foreign(['organization_id', 'branch_id'])->references(['organization_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['organization_id', 'staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_kind CHECK (kind IN ('delivery', 'sale', 'sale_voided', 'count'))");
        DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_change CHECK (kind = 'count' OR change <> 0)");
        DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_counted CHECK ((kind = 'count') = (counted IS NOT NULL))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
