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
     * A fee for cancelling a class or a training session late, or for not
     * coming (ADR 0087): the invoice it was charged with, or who left it
     * off. Such invoices are raised, and may be cancelled, by no staff
     * member.
     */
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->unsignedBigInteger('issued_by_staff_id')->nullable()->change();
        });

        DB::statement('ALTER TABLE invoices DROP CONSTRAINT invoices_cancel_complete');
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_cancel_complete CHECK ((cancelled_at IS NULL) = (cancel_reason IS NULL) AND (cancelled_at IS NOT NULL OR cancelled_by_staff_id IS NULL))');

        foreach (['class_bookings', 'training_sessions'] as $booked) {
            if (! Schema::hasIndex($booked, ['organization_id', 'id'], 'unique')) {
                Schema::table($booked, fn (Blueprint $table) => $table->unique(['organization_id', 'id']));
            }
        }

        Schema::create('missed_fees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('class_booking_id')->nullable()->unique();
            $table->foreignId('training_session_id')->nullable()->unique();
            $table->string('kind', 20);
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->foreignId('invoice_id')->nullable()->unique();
            $table->foreignId('left_off_by_staff_id')->nullable();
            $table->timestampsTz();

            $table->foreign(['organization_id', 'class_booking_id'])->references(['organization_id', 'id'])->on('class_bookings')->cascadeOnDelete();
            $table->foreign(['organization_id', 'training_session_id'])->references(['organization_id', 'id'])->on('training_sessions')->cascadeOnDelete();
            $table->foreign(['organization_id', 'invoice_id'])->references(['organization_id', 'id'])->on('invoices')->restrictOnDelete();
            $table->foreign(['organization_id', 'left_off_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE missed_fees ADD CONSTRAINT missed_fees_of_one_thing CHECK ((class_booking_id IS NULL) <> (training_session_id IS NULL))');
        DB::statement('ALTER TABLE missed_fees ADD CONSTRAINT missed_fees_charged_or_left_off CHECK ((invoice_id IS NULL) <> (left_off_by_staff_id IS NULL))');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('missed_fees');
    }
};
