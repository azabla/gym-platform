<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The features a gym's owners switched off (ADR 0082). One switched back
     * on has no row.
     */
    public function up(): void
    {
        Schema::create('gym_hidden_features', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('feature', 30);
            $table->date('hidden_on');
            $table->foreignId('hidden_by_staff_id')->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'feature']);
            $table->foreign(['organization_id', 'hidden_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gym_hidden_features');
    }
};
