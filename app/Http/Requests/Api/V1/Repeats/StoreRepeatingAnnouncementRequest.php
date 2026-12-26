<?php

namespace App\Http\Requests\Api\V1\Repeats;

use App\Domains\Announcements\Models\RepeatingAnnouncement;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class StoreRepeatingAnnouncementRequest extends FormRequest
{
    use RepeatRules;

    /**
     * Owners and managers make announcements repeat (ADR 0066).
     */
    public function authorize(): Response|bool
    {
        return Gate::inspect('create', RepeatingAnnouncement::class);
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
