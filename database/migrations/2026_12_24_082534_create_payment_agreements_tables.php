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
     * Paying in parts (ADR 0077): what a member and the desk agreed about
     * the money owed on one membership, training pack or class pass, as
     * parts with a date and an amount each. Which parts are paid or late is
     * worked out from the payments, never stored. A sale has one running
     * agreement; agreeing again ends the one before, without a reason. The
     * limits are what the desk may agree on its own, one row a gym.
     */
    public function up(): void
    {
        Schema::create('agreement_limits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('most_parts');
            $table->unsignedSmallInteger('most_days');
            $table->timestampsTz();
        });

        DB::statement('ALTER TABLE agreement_limits ADD CONSTRAINT agreement_limits_in_range CHECK (most_parts BETWEEN 0 AND 12 AND most_days BETWEEN 1 AND 366)');

        Schema::create('payment_agreements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('member_id');
            $table->unsignedBigInteger('membership_id')->nullable();
            $table->unsignedBigInteger('training_pack_id')->nullable();
            $table->unsignedBigInteger('class_pass_id')->nullable();
            $table->unsignedBigInteger('agreed_by_staff_id');
            $table->date('agreed_on');
            $table->string('note', 500)->nullable();
            $table->timestampTz('ended_at')->nullable();
            $table->unsignedBigInteger('ended_by_staff_id')->nullable();
            $table->string('end_reason', 500)->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'member_id']);
            $table->index('membership_id');
            $table->index('training_pack_id');
            $table->index('class_pass_id');
            $table->foreign(['organization_id', 'member_id'])->references(['organization_id', 'id'])->on('members')->restrictOnDelete();
            $table->foreign(['organization_id', 'membership_id'])->references(['organization_id', 'id'])->on('memberships')->restrictOnDelete();
            $table->foreign(['organization_id', 'training_pack_id'])->references(['organization_id', 'id'])->on('training_packs')->restrictOnDelete();
            $table->foreign(['organization_id', 'class_pass_id'])->references(['organization_id', 'id'])->on('class_passes')->restrictOnDelete();
            $table->foreign(['organization_id', 'agreed_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'ended_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE payment_agreements ADD CONSTRAINT payment_agreements_about_one_sale CHECK (num_nonnulls(membership_id, training_pack_id, class_pass_id) = 1)');
        DB::statement('ALTER TABLE payment_agreements ADD CONSTRAINT payment_agreements_end_complete CHECK ((ended_at IS NULL) = (ended_by_staff_id IS NULL) AND (end_reason IS NULL OR ended_at IS NOT NULL))');
        DB::statement('CREATE UNIQUE INDEX payment_agreements_one_running_a_membership ON payment_agreements (membership_id) WHERE ended_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX payment_agreements_one_running_a_pack ON payment_agreements (training_pack_id) WHERE ended_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX payment_agreements_one_running_a_pass ON payment_agreements (class_pass_id) WHERE ended_at IS NULL');

        Schema::create('agreed_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('payment_agreement_id');
            $table->unsignedSmallInteger('number');
            $table->date('due_on');
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);

            $table->unique(['organization_id', 'id']);
            $table->unique(['payment_agreement_id', 'number']);
            $table->unique(['payment_agreement_id', 'due_on']);
            $table->index(['organization_id', 'due_on']);
            $table->foreign(['organization_id', 'payment_agreement_id'])->references(['organization_id', 'id'])->on('payment_agreements')->cascadeOnDelete();
        });

        DB::statement('ALTER TABLE agreed_parts ADD CONSTRAINT agreed_parts_amount_positive CHECK (amount_minor > 0)');
        DB::statement('ALTER TABLE agreed_parts ADD CONSTRAINT agreed_parts_number CHECK (number BETWEEN 1 AND 12)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('agreed_parts');
        Schema::dropIfExists('payment_agreements');
        Schema::dropIfExists('agreement_limits');
    }
};
