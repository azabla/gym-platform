<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A branch's opening float (ADR 0067): the change its drawer starts
     * with, which every cash count there expects on top of the cash taken.
     * 0 keeps counts as they were.
     */
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->bigInteger('cash_float_minor')->default(0)->after('address');
            $table->char('cash_float_currency', 3)->default('ETB')->after('cash_float_minor');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn(['cash_float_minor', 'cash_float_currency']);
        });
    }
};
