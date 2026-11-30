<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Organizations\Models\AnnouncedHoliday;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\EthiopianCalendar\Holiday;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HolidayController extends Controller
{
    /**
     * Ethiopia's public holidays from ?from= to ?to= (both "YYYY-MM-DD";
     * today to a year on unless given, at most 366 days), by date, named in
     * the staff member's language, with the Ethiopian date (ADR 0051).
     */
    public function index(Request $request, CurrentOrganization $currentOrganization): JsonResponse
    {
        $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $today = $currentOrganization->get()->today();
        $from = $request->filled('from') ? CarbonImmutable::parse($request->string('from')->toString()) : $today;
        $to = $request->filled('to') ? CarbonImmutable::parse($request->string('to')->toString()) : $from->addYear();

        if ($from->diffInDays($to) > 366) {
            return response()->json(['message' => __('Ask for at most a year of holidays.'), 'errors' => ['to' => [__('Ask for at most a year of holidays.')]]], 422);
        }

        $language = app()->getLocale();

        return response()->json(['data' => array_map(fn (Holiday $holiday): array => [
            'holiday' => $holiday->holiday->value,
            'name' => __($holiday->holiday->label()),
            'date' => $holiday->date,
            'ethiopian_date' => $holiday->ethiopianDate()->dayAndMonthIn($language).' '.$holiday->ethiopianDate()->year,
        ], AnnouncedHoliday::holidaysBetween($from, $to))]);
    }
}
