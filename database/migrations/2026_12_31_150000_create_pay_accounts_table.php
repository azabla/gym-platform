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
     * The bank account a staff member's pay is sent to (ADR 0086). One they
     * or an accountant entered waits until an owner confirms it, and the one
     * before stays in use until then. The number is encrypted.
     */
    public function up(): void
    {
        Schema::create('pay_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('staff_id');
            $table->string('status', 20);
            $table->string('bank', 20);
            // The name of a bank that isn't in the list.
            $table->string('other_bank', 60)->nullable();
            $table->string('holder_name', 100);
            $table->text('number');
            $table->string('last_four', 4);
            $table->foreignId('entered_by_staff_id');
            $table->timestampTz('answered_at')->nullable();
            $table->foreignId('answered_by_staff_id')->nullable();
            $table->string('refuse_reason', 200)->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            // At most one in use, one waiting and the last one refused.
            $table->unique(['organization_id', 'staff_id', 'status']);

            $table->foreign(['organization_id', 'staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'entered_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'answered_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement("ALTER TABLE pay_accounts ADD CONSTRAINT pay_accounts_other_bank_is_named CHECK ((bank = 'other') = (other_bank IS NOT NULL))");
        DB::statement("ALTER TABLE pay_accounts ADD CONSTRAINT pay_accounts_answered_together CHECK ((status = 'waiting') = (answered_at IS NULL) AND (answered_at IS NULL) = (answered_by_staff_id IS NULL) AND (status = 'refused') = (refuse_reason IS NOT NULL))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pay_accounts');
    }
};
