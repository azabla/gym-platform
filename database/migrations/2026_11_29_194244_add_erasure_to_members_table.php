<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A member who asked to be erased (ADR 0049): when an owner asked for it,
 * who, why, the day their details are erased unless it is undone, and when
 * that was done.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->timestamp('erase_requested_at')->nullable();
            $table->unsignedBigInteger('erase_requested_by_staff_id')->nullable();
            $table->text('erase_reason')->nullable();
            $table->date('erase_on')->nullable();
            $table->timestamp('erased_at')->nullable();

            $table->foreign(['organization_id', 'erase_requested_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->index(['erase_on']);
        });

        DB::statement('ALTER TABLE members ADD CONSTRAINT members_erasure_requested_together CHECK ((erase_requested_at IS NULL) = (erase_on IS NULL))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE members DROP CONSTRAINT members_erasure_requested_together');

        Schema::table('members', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'erase_requested_by_staff_id']);
            $table->dropIndex(['erase_on']);
            $table->dropColumn(['erase_requested_at', 'erase_requested_by_staff_id', 'erase_reason', 'erase_on', 'erased_at']);
        });
    }
};
