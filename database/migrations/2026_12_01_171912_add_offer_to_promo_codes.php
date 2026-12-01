<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Codes given to many members at once share the offer's name, such as
     * "Win back December", so they can be found and counted together
     * (ADR 0062).
     */
    public function up(): void
    {
        Schema::table('promo_codes', function (Blueprint $table) {
            $table->string('offer', 60)->nullable()->after('note');

            $table->index(['organization_id', 'offer']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('promo_codes', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'offer']);
            $table->dropColumn('offer');
        });
    }
};
