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
     * A bank file is the approved pay of a month to send through one bank
     * (ADR 0086), each line with the account as it was when the file was
     * made. A pay is in one file at a time: a line is released when the file
     * is cancelled, its transfer failed or the payment is undone.
     */
    public function up(): void
    {
        Schema::create('bank_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->date('month');
            $table->string('bank', 20);
            $table->string('other_bank', 60)->nullable();
            $table->foreignId('made_by_staff_id');
            $table->timestampTz('paid_at')->nullable();
            $table->foreignId('paid_by_staff_id')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignId('cancelled_by_staff_id')->nullable();
            $table->timestampsTz();

            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'month']);

            $table->foreign(['organization_id', 'made_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'paid_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
            $table->foreign(['organization_id', 'cancelled_by_staff_id'])->references(['organization_id', 'id'])->on('staff')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE bank_files ADD CONSTRAINT bank_files_paid_or_cancelled CHECK ((paid_at IS NULL) = (paid_by_staff_id IS NULL) AND (cancelled_at IS NULL) = (cancelled_by_staff_id IS NULL) AND (paid_at IS NULL OR cancelled_at IS NULL))');

        Schema::create('bank_file_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('bank_file_id');
            $table->foreignId('month_pay_id');
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('holder_name', 100);
            // Encrypted, and forgotten once the file is paid or cancelled.
            $table->text('number')->nullable();
            $table->string('last_four', 4);
            // From when the pay may go in another file.
            $table->timestampTz('released_at')->nullable();
            $table->timestampsTz();

            $table->index(['organization_id', 'bank_file_id']);

            $table->foreign(['organization_id', 'bank_file_id'])->references(['organization_id', 'id'])->on('bank_files')->cascadeOnDelete();
            $table->foreign(['organization_id', 'month_pay_id'])->references(['organization_id', 'id'])->on('month_pays')->restrictOnDelete();
        });

        DB::statement('CREATE UNIQUE INDEX bank_file_lines_one_file_at_a_time ON bank_file_lines (month_pay_id) WHERE released_at IS NULL');
        DB::statement('ALTER TABLE bank_file_lines ADD CONSTRAINT bank_file_lines_send_something CHECK (amount_minor > 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('bank_file_lines');
        Schema::dropIfExists('bank_files');
    }
};
