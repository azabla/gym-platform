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
     * An offer to many members scheduled for later (ADR 0064): its terms, the
     * members chosen when it was scheduled, and when it goes. Once given it
     * keeps how many got a code and how many were skipped; a cancelled one
     * never goes. Links include organization_id, so none can point at
     * another gym.
     */
    public function up(): void
    {
        Schema::create('scheduled_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('scheduled_by_staff_id');
            $table->string('offer', 60);
            $table->string('discount', 20);
            $table->date('ends_on');
            $table->boolean('covers_plans')->default(true);
            $table->boolean('covers_training')->default(true);
            $table->boolean('covers_class_passes')->default(true);
            $table->string('note', 200)->nullable();
            $table->timestampTz('send_at');
            $table->timestampTz('sent_at')->nullable();
            $table->unsignedInteger('given_count')->nullable();
            $table->unsignedInteger('skipped_count')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'send_at']);

            $table->foreign(['organization_id', 'scheduled_by_staff_id'])
                ->references(['organization_id', 'id'])->on('staff')
                ->restrictOnDelete();
        });

        DB::statement('ALTER TABLE scheduled_offers ADD CONSTRAINT scheduled_offers_sent_or_cancelled CHECK (sent_at IS NULL OR cancelled_at IS NULL)');
        DB::statement('CREATE INDEX scheduled_offers_due ON scheduled_offers (send_at) WHERE sent_at IS NULL AND cancelled_at IS NULL');

        Schema::create('scheduled_offer_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('scheduled_offer_id');
            $table->foreignId('member_id');

            $table->unique(['scheduled_offer_id', 'member_id']);
            $table->index(['organization_id', 'member_id']);

            $table->foreign(['organization_id', 'scheduled_offer_id'])
                ->references(['organization_id', 'id'])->on('scheduled_offers')
                ->cascadeOnDelete();
            $table->foreign(['organization_id', 'member_id'])
                ->references(['organization_id', 'id'])->on('members')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('scheduled_offer_members');
        Schema::dropIfExists('scheduled_offers');
    }
};
