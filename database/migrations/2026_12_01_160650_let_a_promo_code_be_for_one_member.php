<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A promo code can be given to one member only (ADR 0061), such as a
     * win-back or an apology, with a note for staff on why. Its composite
     * foreign key keeps it to a member of the same gym.
     */
    public function up(): void
    {
        Schema::table('promo_codes', function (Blueprint $table) {
            $table->foreignId('member_id')->nullable()->after('organization_id');
            $table->string('note', 200)->nullable()->after('class_passes_cover');

            $table->index(['organization_id', 'member_id']);

            $table->foreign(['organization_id', 'member_id'])->references(['organization_id', 'id'])->on('members')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('promo_codes', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'member_id']);
            $table->dropIndex(['organization_id', 'member_id']);
            $table->dropColumn(['member_id', 'note']);
        });
    }
};
