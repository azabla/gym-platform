<?php

namespace App\Http\Requests\Api\V1\Concerns;

use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Training\Enums\Measure;
use App\Domains\Training\Exceptions\ProgressRefused;
use App\Domains\Training\Models\Measurement;
use App\Domains\Training\Models\ProgressGoal;
use App\Http\Resources\V1\ProgressGoalResource;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Member progress in the APIs (ADR 0074), the same for the members app and
 * the staff app: recording a day's measurements, setting a goal, and the
 * overview of where the member stands. The ranges of each measure are the
 * domain's to refuse, as 422s on the measure's field.
 */
final class ProgressFields
{
    /**
     * Record the request's measurements for the member, by the staff member
     * or, with none, by the member themselves.
     *
     * @throws ProgressRefused
     */
    public static function record(Request $request, Member $member, ?Staff $by): Measurement
    {
        $request->validate([
            'taken_on' => ['required', 'date_format:Y-m-d'],
            ...collect(Measure::cases())->mapWithKeys(fn (Measure $measure): array => [$measure->value => ['nullable', 'numeric']])->all(),
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        return Measurement::record(
            $member,
            CarbonImmutable::parse($request->string('taken_on')->toString()),
            $request->only(array_map(fn (Measure $measure): string => $measure->value, Measure::cases())),
            $by,
            $request->filled('note') ? $request->string('note')->toString() : null,
        );
    }

    /**
     * Set the member the request's goal, from the measure's latest value.
     *
     * @throws ProgressRefused
     */
    public static function setGoal(Request $request, Member $member, ?Staff $by): ProgressGoal
    {
        $request->validate([
            'measure' => ['required', Rule::enum(Measure::class)],
            'target' => ['required', 'numeric'],
            'by_on' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return ProgressGoal::set(
            $member,
            $request->enum('measure', Measure::class) ?? Measure::Weight,
            (float) $request->input('target'),
            $request->filled('by_on') ? CarbonImmutable::parse($request->string('by_on')->toString()) : null,
            $by,
        );
    }

    /**
     * Where the member stands: the measures there are, with their units and
     * limits; the latest of each measured with the first and the change
     * since; the BMI from the latest weight and height; and the open goals.
     *
     * @return array<string, mixed>
     */
    public static function overviewOf(Member $member): array
    {
        $latest = Measurement::latestOf($member);
        $first = Measurement::firstOf($member);
        $goals = ProgressGoal::query()->where('member_id', $member->id)->open()->orderBy('id')->get();
        ProgressGoalResource::loadDetails(...$goals->all());

        return [
            'measures' => array_map(fn (Measure $measure): array => [
                'key' => $measure->value,
                'label' => __($measure->label()),
                'unit' => $measure->unit(),
                'least' => $measure->least(),
                'most' => $measure->most(),
                'decimals' => $measure->decimals(),
            ], Measure::cases()),
            'latest' => (object) collect($latest)->map(fn (array $now, string $measure): array => [
                'value' => $now['value'],
                'taken_on' => $now['taken_on']->toDateString(),
                'first_value' => $first[$measure]['value'],
                'first_taken_on' => $first[$measure]['taken_on']->toDateString(),
                'change' => round($now['value'] - $first[$measure]['value'], Measure::from($measure)->decimals()),
            ])->all(),
            'bmi' => isset($latest['weight'], $latest['height']) ? Measurement::bmiFrom($latest['weight']['value'], $latest['height']['value']) : null,
            'goals' => ProgressGoalResource::collection($goals),
        ];
    }
}
