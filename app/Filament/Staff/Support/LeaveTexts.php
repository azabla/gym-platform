<?php

declare(strict_types=1);

namespace App\Filament\Staff\Support;

use App\Domains\Organizations\Enums\LeaveKind;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shifts\Leave\LeaveFacts;
use App\Domains\Shifts\Models\LeaveRequest;
use Carbon\CarbonImmutable;

/**
 * Time off in words (ADR 0085), the same for who asks and who answers.
 */
final class LeaveTexts
{
    /**
     * "9 Dec 2026", or "9 Dec 2026 to 12 Dec 2026".
     */
    public static function days(CarbonImmutable $startsOn, CarbonImmutable $endsOn): string
    {
        return $startsOn->equalTo($endsOn)
            ? Dates::short($startsOn)
            : __(':from to :to', ['from' => Dates::short($startsOn), 'to' => Dates::short($endsOn)]);
    }

    /**
     * What the days take, as they are chosen: "Takes 3 days they would have
     * worked. 11 annual days left after it." Empty until both are chosen.
     *
     * @return list<string>
     */
    public static function whatItTakes(Staff $person, mixed $kind, mixed $startsOn, mixed $endsOn): array
    {
        $kind = $kind instanceof LeaveKind ? $kind : LeaveKind::tryFrom((string) $kind);

        if ($kind === null || ! is_string($startsOn) || ! is_string($endsOn) || $startsOn === '' || $endsOn < $startsOn || CarbonImmutable::parse($startsOn)->diffInDays(CarbonImmutable::parse($endsOn)) > 366) {
            return [];
        }

        return self::lines(LeaveFacts::of($person, $kind, CarbonImmutable::parse($startsOn), CarbonImmutable::parse($endsOn)));
    }

    /**
     * What whoever answers needs to know: that, a trainer's bookings, and who
     * else is off.
     *
     * @return list<string>
     */
    public static function forWhoeverAnswers(LeaveRequest $request): array
    {
        $person = $request->staff;

        if ($person === null || $request->kind === null) {
            return [];
        }

        $others = LeaveFacts::othersOff($person, $request->starts_on, $request->ends_on);

        return [
            ...self::lines(LeaveFacts::of($person, $request->kind, $request->starts_on, $request->ends_on)),
            $others === [] ? __('Nobody else at their branches is off then.') : __('Also off then: :names.', ['names' => implode(', ', $others)]),
        ];
    }

    /**
     * @return list<string>
     */
    private static function lines(LeaveFacts $facts): array
    {
        $lines = [
            trans_choice('{0} No working days are in it.|{1} It takes 1 working day.|[2,*] It takes :count working days.', $facts->days)
                .($facts->minutes === 0 ? '' : ' '.__('Shifts: :time.', ['time' => ShiftTexts::duration($facts->minutes)])),
        ];

        foreach ($facts->leftAfter as $lastDay => $left) {
            $lines[] = $left < 0
                ? trans_choice('{1} 1 annual day more than there is until :day.|[2,*] :count annual days more than there are until :day.', -$left, ['day' => Dates::short($lastDay)])
                : trans_choice('{0} No annual days left after it until :day.|{1} 1 annual day left after it until :day.|[2,*] :count annual days left after it until :day.', $left, ['day' => Dates::short($lastDay)]);
        }

        if ($facts->sessions > 0) {
            $lines[] = trans_choice('{1} 1 training session on those days is cancelled, and the member told.|[2,*] :count training sessions on those days are cancelled, and the members told.', $facts->sessions);
        }

        if ($facts->classes > 0) {
            $lines[] = trans_choice('{1} 1 class on those days needs another trainer.|[2,*] :count classes on those days need another trainer.', $facts->classes);
        }

        return $lines;
    }
}
