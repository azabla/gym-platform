<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * How many SMS each gym sent in each month where it is, and how many were
     * held at its plan's limit (ADR 0084), counted in parts as providers
     * charge, with no phone or text; and when its owners were told that they
     * were nearly out, and out.
     */
    public function up(): void
    {
        Schema::create('gym_sms_counts', function (Blueprint $table) {
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->date('month');
            $table->unsignedInteger('sent')->default(0);
            $table->unsignedInteger('held')->default(0);
            $table->timestampTz('told_nearly_out_at')->nullable();
            $table->timestampTz('told_out_at')->nullable();
            $table->primary(['organization_id', 'month']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('gym_sms_counts');
    }
};
