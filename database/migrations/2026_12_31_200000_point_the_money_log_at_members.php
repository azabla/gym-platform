<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The money log names no member (ADR 0049), but entries about invoices,
 * parts agreed, shop sales and fees kept a member's name as it was written,
 * which erasing them couldn't reach. Each now points at the member instead,
 * whose name is looked up when it is read (ADR 0088). This is the one time
 * entries already written are changed; the log is locked again right after.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_records', function (Blueprint $table): void {
            $table->unsignedBigInteger('member_id')->nullable();
            $table->foreign(['organization_id', 'member_id'])->references(['organization_id', 'id'])->on('members')->restrictOnDelete();
            $table->index('member_id');
        });

        $memberOf = [
            'invoice' => 'SELECT member_id FROM invoices WHERE id = subject_id',
            'repeating_invoice' => 'SELECT member_id FROM repeating_invoices WHERE id = subject_id',
            'payment_agreement' => 'SELECT member_id FROM payment_agreements WHERE id = subject_id',
            'shop_sale' => 'SELECT member_id FROM shop_sales WHERE id = subject_id',
            'missed_fee' => 'SELECT COALESCE(class_bookings.member_id, training_sessions.member_id) FROM missed_fees
                LEFT JOIN class_bookings ON class_bookings.id = missed_fees.class_booking_id
                LEFT JOIN training_sessions ON training_sessions.id = missed_fees.training_session_id
                WHERE missed_fees.id = subject_id',
        ];

        DB::statement('ALTER TABLE activity_records DISABLE TRIGGER activity_records_are_kept');

        foreach ($memberOf as $subject => $member) {
            DB::statement("UPDATE activity_records SET member_id = ({$member}), details = details - 'member' WHERE subject_type = '{$subject}' AND jsonb_exists(details, 'member')");
        }

        DB::statement('ALTER TABLE activity_records ENABLE TRIGGER activity_records_are_kept');
    }

    public function down(): void
    {
        Schema::table('activity_records', function (Blueprint $table): void {
            $table->dropColumn('member_id');
        });
    }
};
