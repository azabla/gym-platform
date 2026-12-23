<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Letters and digits that aren't mistaken for each other: no I, O, 0 or 1. */
    private const LETTERS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /**
     * Run the migrations.
     *
     * Members bring friends (ADR 0076): each member has a code to share, and
     * a lead and a member know the member who sent them. An erased member has
     * no code.
     */
    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->string('referral_code', 12)->nullable();
            $table->foreignId('referred_by_member_id')->nullable();
            $table->timestampTz('referred_at')->nullable();

            $table->unique(['organization_id', 'referral_code']);
            $table->index(['organization_id', 'referred_by_member_id']);

            $table->foreign(['organization_id', 'referred_by_member_id'])->references(['organization_id', 'id'])->on('members')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE members ADD CONSTRAINT members_not_referred_by_themselves CHECK (referred_by_member_id IS NULL OR referred_by_member_id <> id)');

        Schema::table('leads', function (Blueprint $table) {
            $table->foreignId('referred_by_member_id')->nullable();

            $table->index(['organization_id', 'referred_by_member_id']);

            $table->foreign(['organization_id', 'referred_by_member_id'])->references(['organization_id', 'id'])->on('members')->restrictOnDelete();
        });

        $this->giveCodesToMembersThereAre();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'referred_by_member_id']);
            $table->dropIndex(['organization_id', 'referred_by_member_id']);
            $table->dropColumn('referred_by_member_id');
        });

        DB::statement('ALTER TABLE members DROP CONSTRAINT members_not_referred_by_themselves');

        Schema::table('members', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'referred_by_member_id']);
            $table->dropIndex(['organization_id', 'referred_by_member_id']);
            $table->dropUnique(['organization_id', 'referral_code']);
            $table->dropColumn(['referral_code', 'referred_by_member_id', 'referred_at']);
        });
    }

    private function giveCodesToMembersThereAre(): void
    {
        $taken = [];

        DB::table('members')->whereNull('erased_at')->select(['id', 'organization_id'])->chunkById(500, function ($members) use (&$taken): void {
            foreach ($members as $member) {
                do {
                    $code = '';

                    for ($i = 0; $i < 6; $i++) {
                        $code .= self::LETTERS[random_int(0, strlen(self::LETTERS) - 1)];
                    }
                } while (isset($taken["{$member->organization_id}:{$code}"]));

                $taken["{$member->organization_id}:{$code}"] = true;
                DB::table('members')->where('id', $member->id)->update(['referral_code' => $code]);
            }
        });
    }
};
