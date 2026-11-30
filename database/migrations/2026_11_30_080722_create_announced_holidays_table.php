<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The days of the Islamic public holidays, which depend on the moon and are
 * announced each year (ADR 0051): one row a holiday a year, for every gym.
 * Seeded with the expected dates to 2030, which platform admins correct
 * when the day is announced.
 */
return new class extends Migration
{
    /** [holiday, expected Gregorian date] */
    private const EXPECTED = [
        ['eid_al_fitr', '2026-03-20'], ['eid_al_adha', '2026-05-27'], ['mawlid', '2026-08-26'],
        ['eid_al_fitr', '2027-03-10'], ['eid_al_adha', '2027-05-17'], ['mawlid', '2027-08-15'],
        ['eid_al_fitr', '2028-02-27'], ['eid_al_adha', '2028-05-05'], ['mawlid', '2028-08-04'],
        ['eid_al_fitr', '2029-02-15'], ['eid_al_adha', '2029-04-24'], ['mawlid', '2029-07-24'],
        ['eid_al_fitr', '2030-02-05'], ['eid_al_adha', '2030-04-14'], ['mawlid', '2030-07-13'],
    ];

    public function up(): void
    {
        Schema::create('announced_holidays', function (Blueprint $table) {
            $table->id();
            $table->string('holiday', 30);
            $table->date('date');
            $table->timestamps();

            $table->unique(['holiday', 'date']);
            $table->index('date');
        });

        DB::statement("ALTER TABLE announced_holidays ADD CONSTRAINT announced_holidays_holiday_is_announced CHECK (holiday IN ('eid_al_fitr', 'eid_al_adha', 'mawlid'))");

        $now = now();
        DB::table('announced_holidays')->insert(array_map(
            fn (array $row): array => ['holiday' => $row[0], 'date' => $row[1], 'created_at' => $now, 'updated_at' => $now],
            self::EXPECTED,
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('announced_holidays');
    }
};
