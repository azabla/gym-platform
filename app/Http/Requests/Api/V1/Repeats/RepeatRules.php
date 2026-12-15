<?php

namespace App\Http\Requests\Api\V1\Repeats;

use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Repeats\Repetition;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The fields of something that repeats to a saved audience (ADR 0066):
 * when it repeats, and the audience, as both repeating offers and
 * repeating announcements take them.
 *
 * @mixin FormRequest
 */
trait RepeatRules
{
    /**
     * @return array<string, array<mixed>>
     */
    protected function repeatRules(bool $required): array
    {
        $presence = $required ? 'required' : 'sometimes';
        $frequency = $this->input('frequency');

        return [
            'audience_id' => [$presence, 'integer', Rule::exists('audiences', 'id')->where('organization_id', app(CurrentOrganization::class)->id())],
            'frequency' => [$presence, Rule::in([Repetition::MONTHLY, Repetition::WEEKLY])],
            'day' => [$required ? 'required' : 'required_with:frequency', 'integer', 'min:1', 'max:'.($frequency === Repetition::WEEKLY ? 7 : 28)],
            'time' => [$required ? 'required' : 'required_with:frequency', 'date_format:H:i'],
            'starts_on' => [$required ? 'required' : 'required_with:frequency', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
        ];
    }

    /**
     * Get the custom messages for the validator's rules.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'day.max' => $this->input('frequency') === Repetition::WEEKLY ? 'Choose a weekday from 1 (Monday) to 7 (Sunday).' : 'Choose a day from 1 to 28, so it comes every month.',
        ];
    }

    /**
     * When it repeats, as sent, in the gym's time zone.
     */
    public function repetition(): Repetition
    {
        return new Repetition(
            $this->string('frequency')->toString(),
            $this->integer('day'),
            $this->string('time')->toString(),
            app(CurrentOrganization::class)->get()->timezone,
            $this->string('starts_on')->toString(),
            $this->filled('ends_on') ? $this->string('ends_on')->toString() : null,
        );
    }
}
