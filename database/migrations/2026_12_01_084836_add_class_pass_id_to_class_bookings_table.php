<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A place in a class booked with a class pass, not through the member's
     * plan, names the pass it holds a class of (ADR 0057). A waiting place
     * holds none until it is given a place.
     */
    public function up(): void
    {
        Schema::table('class_bookings', function (Blueprint $table) {
            $table->foreignId('class_pass_id')->nullable()->after('member_id');

            $table->index(['organization_id', 'class_pass_id', 'status']);

            $table->foreign(['organization_id', 'class_pass_id'])->references(['organization_id', 'id'])->on('class_passes')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('class_bookings', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'class_pass_id']);
            $table->dropIndex(['organization_id', 'class_pass_id', 'status']);
            $table->dropColumn('class_pass_id');
        });
    }
};
