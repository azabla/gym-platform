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
     * People who asked about joining (ADR 0075): who they are, where they
     * came from, who follows them up and when, where they stand, and the
     * member they became. One open lead a phone in a gym. Their history of
     * calls, texts, visits and notes goes with them.
     */
    public function up(): void
    {
        Schema::create('leads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('full_name', 120);
            $table->string('phone', 20);
            $table->string('email', 190)->nullable();
            $table->string('source', 20);
            $table->string('interest', 500)->nullable();
            $table->string('status', 20)->default('new');
            $table->date('next_follow_up_on')->nullable();
            $table->unsignedBigInteger('assigned_staff_id')->nullable();
            $table->unsignedBigInteger('added_by_staff_id')->nullable();
            $table->unsignedBigInteger('member_id')->nullable();
            $table->timestampTz('trial_started_at')->nullable();
            $table->timestampTz('joined_at')->nullable();
            $table->timestampTz('lost_at')->nullable();
            $table->string('lost_reason', 500)->nullable();
            $table->timestampTz('last_activity_at');
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'status', 'next_follow_up_on']);
            $table->index(['organization_id', 'phone']);

            $table->foreign(['organization_id', 'branch_id'])->references(['organization_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['organization_id', 'assigned_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'added_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'member_id'])->references(['organization_id', 'id'])->on('members')->cascadeOnDelete();
        });

        DB::statement("ALTER TABLE leads ADD CONSTRAINT leads_status_known CHECK (status IN ('new', 'contacted', 'trial', 'joined', 'lost'))");
        DB::statement("ALTER TABLE leads ADD CONSTRAINT leads_source_known CHECK (source IN ('desk', 'phone_call', 'online_form', 'social_media', 'referral', 'other'))");
        DB::statement("ALTER TABLE leads ADD CONSTRAINT leads_joined_has_member CHECK (status <> 'joined' OR (member_id IS NOT NULL AND joined_at IS NOT NULL))");
        DB::statement("ALTER TABLE leads ADD CONSTRAINT leads_lost_has_moment CHECK ((status = 'lost') = (lost_at IS NOT NULL))");
        DB::statement("CREATE UNIQUE INDEX leads_one_open_a_phone ON leads (organization_id, phone) WHERE status NOT IN ('joined', 'lost')");

        Schema::create('lead_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('lead_id');
            $table->string('kind', 20);
            $table->string('body', 1000);
            $table->unsignedBigInteger('staff_id')->nullable();
            $table->timestampTz('created_at');

            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'lead_id', 'created_at']);

            $table->foreign(['organization_id', 'lead_id'])->references(['organization_id', 'id'])->on('leads')->cascadeOnDelete();
            $table->foreign(['organization_id', 'staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement("ALTER TABLE lead_notes ADD CONSTRAINT lead_notes_kind_known CHECK (kind IN ('call', 'sms', 'visit', 'note', 'signed_up', 'trial', 'joined', 'lost', 'reopened'))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('lead_notes');
        Schema::dropIfExists('leads');
    }
};
