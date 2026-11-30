<?php

namespace App\Http\Requests\Api\V1\Me;

use App\Domains\Members\CurrentMember;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingSession;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Ask for a session of one of the signed-in member's training packs (ADR
 * 0052): a time to come, with its offset (such as 2026-12-02T07:00:00+03:00),
 * and a length the gym offers. It waits for the trainer to confirm or
 * decline, as TrainingPack::refusalToBook() allows.
 */
class AskForTrainingSessionRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'starts_at' => ['required', 'date_format:Y-m-d\TH:i:sP'],
            'minutes' => ['required', 'integer', Rule::in(TrainingSession::LENGTHS)],
        ];
    }

    /**
     * @return array<int, Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $refusal = $this->pack()->refusalToBook($this->startsAt(), $this->integer('minutes'), true, CarbonImmutable::now());

                if ($refusal !== null) {
                    $validator->errors()->add($refusal->field, $refusal->getMessage());
                }
            },
        ];
    }

    /**
     * The member's own training pack at this gym, or a 404.
     */
    public function pack(): TrainingPack
    {
        return once(fn (): TrainingPack => TrainingPack::query()
            ->where('member_id', app(CurrentMember::class)->get()->id)
            ->findOrFail((int) $this->route('training_pack')));
    }

    public function startsAt(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->string('starts_at')->toString())->utc();
    }
}
