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
     * Sales at the desk shop (ADR 0073): numbered per gym (SALE-1, SALE-2,
     * …), at a branch, to a member or a walk-in (no member), with lines of
     * products, a total fixed when sold, and voiding with a reason. A
     * payment may pay for a sale, and only a sale's payment may name no
     * member. A stock change may belong to a sale.
     */
    public function up(): void
    {
        Schema::create('shop_sale_counters', function (Blueprint $table) {
            $table->foreignId('organization_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('last_number');
        });

        Schema::create('shop_sales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('number');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('member_id')->nullable();
            $table->unsignedBigInteger('sold_by_staff_id');
            $table->date('sold_on');
            $table->bigInteger('total_minor');
            $table->char('currency', 3);
            $table->timestampTz('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by_staff_id')->nullable();
            $table->string('void_reason', 500)->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->unique(['organization_id', 'number']);
            $table->index(['organization_id', 'branch_id', 'sold_on']);
            $table->index(['organization_id', 'member_id']);

            $table->foreign(['organization_id', 'branch_id'])->references(['organization_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['organization_id', 'member_id'])->references(['organization_id', 'id'])->on('members')->restrictOnDelete();
            $table->foreign(['organization_id', 'sold_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'voided_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE shop_sales ADD CONSTRAINT shop_sales_total_positive CHECK (total_minor > 0)');
        DB::statement('ALTER TABLE shop_sales ADD CONSTRAINT shop_sales_void_complete CHECK ((voided_at IS NULL) = (voided_by_staff_id IS NULL) AND (voided_at IS NULL) = (void_reason IS NULL))');

        Schema::create('shop_sale_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('shop_sale_id');
            $table->unsignedBigInteger('product_id');
            $table->string('description', 100);
            $table->unsignedInteger('quantity');
            $table->bigInteger('unit_price_minor');
            $table->bigInteger('amount_minor');
            $table->bigInteger('unit_cost_minor')->nullable();
            $table->char('currency', 3);

            $table->index(['organization_id', 'shop_sale_id']);
            $table->index(['organization_id', 'product_id']);

            $table->foreign(['organization_id', 'shop_sale_id'])->references(['organization_id', 'id'])->on('shop_sales')->cascadeOnDelete();
            $table->foreign(['organization_id', 'product_id'])->references(['organization_id', 'id'])->on('products')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE shop_sale_lines ADD CONSTRAINT shop_sale_lines_quantity CHECK (quantity BETWEEN 1 AND 9999)');
        DB::statement('ALTER TABLE shop_sale_lines ADD CONSTRAINT shop_sale_lines_amount CHECK (unit_price_minor > 0 AND amount_minor = unit_price_minor * quantity)');

        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedBigInteger('shop_sale_id')->nullable()->after('invoice_id');
            $table->index(['organization_id', 'shop_sale_id']);
            $table->foreign(['organization_id', 'shop_sale_id'])->references(['organization_id', 'id'])->on('shop_sales')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE payments DROP CONSTRAINT payments_pay_for_one_thing');
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_pay_for_one_thing CHECK (num_nonnulls(membership_id, training_pack_id, class_pass_id, invoice_id, shop_sale_id) = 1)');
        DB::statement('ALTER TABLE payments ALTER COLUMN member_id DROP NOT NULL');
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_name_a_member CHECK (member_id IS NOT NULL OR shop_sale_id IS NOT NULL)');

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->unsignedBigInteger('shop_sale_id')->nullable()->after('staff_id');
            $table->index(['organization_id', 'shop_sale_id']);
            $table->foreign(['organization_id', 'shop_sale_id'])->references(['organization_id', 'id'])->on('shop_sales')->restrictOnDelete();
        });

        DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_of_a_sale CHECK ((kind IN ('sale', 'sale_voided')) = (shop_sale_id IS NOT NULL))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE stock_movements DROP CONSTRAINT stock_movements_of_a_sale');
        DB::statement('DELETE FROM stock_movements WHERE shop_sale_id IS NOT NULL');

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'shop_sale_id']);
            $table->dropIndex(['organization_id', 'shop_sale_id']);
            $table->dropColumn('shop_sale_id');
        });

        DB::statement('DELETE FROM payments WHERE shop_sale_id IS NOT NULL');
        DB::statement('ALTER TABLE payments DROP CONSTRAINT payments_name_a_member');
        DB::statement('ALTER TABLE payments ALTER COLUMN member_id SET NOT NULL');
        DB::statement('ALTER TABLE payments DROP CONSTRAINT payments_pay_for_one_thing');
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_pay_for_one_thing CHECK (num_nonnulls(membership_id, training_pack_id, class_pass_id, invoice_id) = 1)');

        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'shop_sale_id']);
            $table->dropIndex(['organization_id', 'shop_sale_id']);
            $table->dropColumn('shop_sale_id');
        });

        Schema::dropIfExists('shop_sale_lines');
        Schema::dropIfExists('shop_sales');
        Schema::dropIfExists('shop_sale_counters');
    }
};
