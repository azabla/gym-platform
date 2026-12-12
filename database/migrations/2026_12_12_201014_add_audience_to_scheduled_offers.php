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
     * A scheduled offer may go to a saved audience instead of members chosen
     * (ADR 0065), worked out when it goes. One that would reach more than
     * 500 members then isn't given: it keeps when and how many.
     */
    public function up(): void
    {
        Schema::table('scheduled_offers', function (Blueprint $table) {
            $table->foreignId('audience_id')->nullable()->after('scheduled_by_staff_id');
            $table->timestampTz('not_given_at')->nullable()->after('cancelled_at');
            $table->unsignedInteger('not_given_count')->nullable()->after('not_given_at');

            $table->foreign(['organization_id', 'audience_id'])
                ->references(['organization_id', 'id'])->on('audiences')
                ->restrictOnDelete();
        });

        DB::statement('ALTER TABLE scheduled_offers DROP CONSTRAINT scheduled_offers_sent_or_cancelled');
        DB::statement('ALTER TABLE scheduled_offers ADD CONSTRAINT scheduled_offers_one_outcome CHECK (num_nonnulls(sent_at, cancelled_at, not_given_at) <= 1)');
        DB::statement('DROP INDEX scheduled_offers_due');
        DB::statement('CREATE INDEX scheduled_offers_due ON scheduled_offers (send_at) WHERE sent_at IS NULL AND cancelled_at IS NULL AND not_given_at IS NULL');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DROP INDEX scheduled_offers_due');
        DB::statement('CREATE INDEX scheduled_offers_due ON scheduled_offers (send_at) WHERE sent_at IS NULL AND cancelled_at IS NULL');
        DB::statement('ALTER TABLE scheduled_offers DROP CONSTRAINT scheduled_offers_one_outcome');
        DB::statement('ALTER TABLE scheduled_offers ADD CONSTRAINT scheduled_offers_sent_or_cancelled CHECK (sent_at IS NULL OR cancelled_at IS NULL)');

        Schema::table('scheduled_offers', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'audience_id']);
            $table->dropColumn(['audience_id', 'not_given_at', 'not_given_count']);
        });
    }
};
