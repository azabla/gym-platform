<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\RepeatingOffers\Pages;

use App\Domains\Members\Models\Audience;
use App\Domains\Memberships\Exceptions\ScheduledOfferRefused;
use App\Domains\Memberships\Models\RepeatingOffer;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\Resources\RepeatingOffers\RepeatingOfferResource;
use App\Filament\Staff\Support\RepeatFields;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Start an offer repeating to a saved audience.
 */
class CreateRepeatingOffer extends CreateRecord
{
    protected static string $resource = RepeatingOfferResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): RepeatingOffer
    {
        try {
            return RepeatingOffer::start(
                app(CurrentStaff::class)->get(),
                Audience::query()->withTrashed()->findOrFail((int) $data['audience_id']),
                RepeatFields::repetitionIn($data),
                (string) $data['offer'],
                (string) $data['discount'],
                validDays: (int) $data['valid_days'],
                coversPlans: (bool) $data['covers_plans'],
                coversTraining: (bool) $data['covers_training'],
                coversClassPasses: (bool) $data['covers_class_passes'],
                note: filled($data['note'] ?? null) ? (string) $data['note'] : null,
            );
        } catch (ScheduledOfferRefused $refusal) {
            throw ValidationException::withMessages(['data.'.$refusal->field => $refusal->getMessage()]);
        } catch (InvalidArgumentException $invalid) {
            throw ValidationException::withMessages(['data.day' => $invalid->getMessage()]);
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
