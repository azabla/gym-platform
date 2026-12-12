<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\ScheduledOffers\Pages;

use App\Domains\Memberships\Exceptions\ScheduledOfferRefused;
use App\Domains\Memberships\Models\ScheduledOffer;
use App\Filament\Staff\Resources\ScheduledOffers\ScheduledOfferResource;
use Carbon\CarbonImmutable;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * Change an offer that hasn't gone: its terms or when it goes, always a
 * time in the future. Its members stay as chosen.
 */
class EditScheduledOffer extends EditRecord
{
    protected static string $resource = ScheduledOfferResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ScheduledOfferResource::cancelAction(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();

        return [
            ...$data,
            'ends_on' => $record instanceof ScheduledOffer ? $record->ends_on->toDateString() : null,
        ];
    }

    /**
     * @param  ScheduledOffer  $record
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): ScheduledOffer
    {
        try {
            $record->edit([
                'offer' => (string) $data['offer'],
                'discount' => (string) $data['discount'],
                'ends_on' => CarbonImmutable::parse((string) $data['ends_on']),
                'covers_plans' => (bool) $data['covers_plans'],
                'covers_training' => (bool) $data['covers_training'],
                'covers_class_passes' => (bool) $data['covers_class_passes'],
                'note' => filled($data['note'] ?? null) ? (string) $data['note'] : null,
                'send_at' => ScheduledOfferResource::sendAtIn($data),
            ]);
        } catch (ScheduledOfferRefused $refusal) {
            throw ScheduledOfferResource::refusalOnTheForm($refusal);
        }

        return $record;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
