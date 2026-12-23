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
     * What a gym gives for bringing a friend (ADR 0076): one row a gym, with
     * the member's reward and the friend's welcome, each a discount as staff
     * type it or none. The promo codes given name the friend, so each side
     * gets one code a friend, and no staff member, as nobody at the desk
     * gives them.
     */
    public function up(): void
    {
        Schema::create('referral_terms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->unique()->constrained()->restrictOnDelete();
            $table->string('reward', 20)->nullable();
            $table->string('welcome', 20)->nullable();
            $table->timestampsTz();
        });

        Schema::table('promo_codes', function (Blueprint $table) {
            $table->foreignId('referred_member_id')->nullable();

            $table->unique(['organization_id', 'referred_member_id', 'member_id'], 'promo_codes_once_a_friend');

            $table->foreign(['organization_id', 'referred_member_id'])->references(['organization_id', 'id'])->on('members')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE promo_codes ALTER COLUMN created_by_staff_id DROP NOT NULL');
        DB::statement('ALTER TABLE promo_codes ADD CONSTRAINT promo_codes_given_by_someone CHECK (created_by_staff_id IS NOT NULL OR referred_member_id IS NOT NULL)');
        DB::statement('ALTER TABLE promo_codes ADD CONSTRAINT promo_codes_for_a_friend_have_a_member CHECK (referred_member_id IS NULL OR member_id IS NOT NULL)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE promo_codes DROP CONSTRAINT promo_codes_for_a_friend_have_a_member');
        DB::statement('ALTER TABLE promo_codes DROP CONSTRAINT promo_codes_given_by_someone');
        DB::statement('ALTER TABLE promo_codes ALTER COLUMN created_by_staff_id SET NOT NULL');

        Schema::table('promo_codes', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'referred_member_id']);
            $table->dropUnique('promo_codes_once_a_friend');
            $table->dropColumn('referred_member_id');
        });

        Schema::dropIfExists('referral_terms');
    }
};
