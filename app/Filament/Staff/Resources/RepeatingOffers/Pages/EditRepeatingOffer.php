<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\RepeatingOffers\Pages;

use App\Domains\Members\Models\Audience;
use App\Domains\Memberships\Exceptions\ScheduledOfferRefused;
use App\Domains\Memberships\Models\RepeatingOffer;
use App\Filament\Staff\Resources\RepeatingOffers\RepeatingOfferResource;
use App\Filament\Staff\Support\RepeatFields;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Change a repeating offer: its next runs follow, runs already made keep
 * their own terms.
 */
class EditRepeatingOffer extends EditRecord
{
    protected static string $resource = RepeatingOfferResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();

        return $record instanceof RepeatingOffer
            ? [...$data, 'starts_on' => $record->starts_on->toDateString(), 'ends_on' => $record->ends_on?->toDateString()]
            : $data;
    }

    /**
     * @param  RepeatingOffer  $record
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): RepeatingOffer
    {
        try {
            $record->change([
                'audience' => Audience::query()->withTrashed()->findOrFail((int) $data['audience_id']),
                'offer' => (string) $data['offer'],
                'discount' => (string) $data['discount'],
                'valid_days' => (int) $data['valid_days'],
                'covers_plans' => (bool) $data['covers_plans'],
                'covers_training' => (bool) $data['covers_training'],
                'covers_class_passes' => (bool) $data['covers_class_passes'],
                'note' => filled($data['note'] ?? null) ? (string) $data['note'] : null,
                'repetition' => RepeatFields::repetitionIn($data),
            ]);
        } catch (ScheduledOfferRefused $refusal) {
            throw ValidationException::withMessages(['data.'.$refusal->field => $refusal->getMessage()]);
        } catch (InvalidArgumentException $invalid) {
            throw ValidationException::withMessages(['data.day' => $invalid->getMessage()]);
        }

        return $record;
    }

    protected function getHeaderActions(): array
    {
        return [RepeatingOfferResource::stopAction()];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
