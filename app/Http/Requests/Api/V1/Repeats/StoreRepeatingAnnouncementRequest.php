<?php

namespace App\Http\Requests\Api\V1\Repeats;

use App\Domains\Announcements\Models\RepeatingAnnouncement;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreRepeatingAnnouncementRequest extends FormRequest
{
    use RepeatRules;

    /**
     * Owners and managers make announcements repeat (ADR 0066).
     */
    public function authorize(): bool
    {
        return $this->user()->can('create', RepeatingAnnouncement::class);
    }

    /**
     * The audience, what it says and when it repeats.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...$this->repeatRules(required: true),
            'title' => ['required', 'string', 'max:80'],
            'body' => ['required', 'string', 'max:1000'],
        ];
    }
}
