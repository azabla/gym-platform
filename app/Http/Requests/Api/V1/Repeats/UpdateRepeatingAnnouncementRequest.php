<?php

namespace App\Http\Requests\Api\V1\Repeats;

use App\Domains\Announcements\Models\RepeatingAnnouncement;
use App\Domains\Members\Models\Audience;
use App\Domains\Shared\Repeats\Repetition;
use Illuminate\Contracts\Validation\ValidationRule;

class UpdateRepeatingAnnouncementRequest extends StoreRepeatingAnnouncementRequest
{
    /**
     * Owners, or the manager who made it.
     */
    public function authorize(): bool
    {
        $repeating = $this->route('repeating_announcement');

        return $repeating instanceof RepeatingAnnouncement && $this->user()->can('update', $repeating);
    }

    /**
     * Only the fields sent change; the pattern's fields come together.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...$this->repeatRules(required: false),
            'title' => ['sometimes', 'string', 'max:80'],
            'body' => ['sometimes', 'string', 'max:1000'],
        ];
    }

    /**
     * What to change, as RepeatingAnnouncement::change() takes it.
     *
     * @return array{audience?: Audience, title?: string, body?: string, repetition?: Repetition}
     */
    public function changes(): array
    {
        $changes = [];

        if ($this->filled('audience_id')) {
            $changes['audience'] = Audience::query()->withTrashed()->findOrFail($this->integer('audience_id'));
        }

        foreach (['title', 'body'] as $field) {
            if ($this->has($field)) {
                $changes[$field] = $this->string($field)->toString();
            }
        }

        if ($this->has('frequency')) {
            $changes['repetition'] = $this->repetition();
        }

        return $changes;
    }
}
