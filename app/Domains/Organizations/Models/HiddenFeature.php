<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Models;

use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Organizations\Events\GymFeaturesSwitched;
use App\Domains\Organizations\Packages\Exceptions\NotInPackage;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * A feature the gym's owners switched off because the gym doesn't use it
 * (ADR 0082). It is finished as one the plan no longer includes, then hidden;
 * nothing is deleted, and it can be switched on again. Ask Packages what the
 * gym has, never this.
 *
 * @property int $organization_id
 * @property Feature $feature
 * @property CarbonImmutable $hidden_on
 * @property int|null $hidden_by_staff_id
 */
class HiddenFeature extends Model
{
    use BelongsToOrganization;

    protected $table = 'gym_hidden_features';

    /**
     * Switch off exactly the features given, and on the rest of what the
     * gym's plan includes. What the plan lacks can't be switched off, and one
     * switched off before the plan lost it stays off.
     *
     * @param  list<Feature>  $features
     *
     * @throws NotInPackage
     */
    public static function setTo(Organization $gym, array $features, Staff $by): void
    {
        DB::transaction(function () use ($gym, $features, $by): void {
            // One change at a time for a gym.
            Organization::query()->whereKey($gym->getKey())->lockForUpdate()->first();

            $packages = app(Packages::class);
            $hidden = self::query()->where('organization_id', $gym->getKey())->get()->keyBy(fn (self $one): string => $one->feature->value);
            $switched = [];

            foreach (Feature::cases() as $feature) {
                $was = $hidden->get($feature->value);
                $isHidden = in_array($feature, $features, true);

                if ($isHidden === ($was !== null) || ($was !== null && ! $packages->inPlan($gym)->includes($feature))) {
                    continue;
                }

                if ($was !== null) {
                    $was->delete();
                    Activity::record(ActivityAction::FeatureShown, $was, $by, null, ['feature' => $feature->value]);
                } else {
                    if (! $packages->inPlan($gym)->includes($feature)) {
                        throw NotInPackage::feature($feature);
                    }

                    $new = (new self)->forceFill(['organization_id' => $gym->getKey(), 'feature' => $feature, 'hidden_on' => $gym->today(), 'hidden_by_staff_id' => $by->getKey()]);
                    $new->save();
                    Activity::record(ActivityAction::FeatureHidden, $new, $by, null, ['feature' => $feature->value]);
                }

                $switched[] = $feature;
            }

            $packages->forget();

            if ($switched !== []) {
                GymFeaturesSwitched::dispatch((int) $gym->getKey(), $switched);
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'feature' => Feature::class,
            'hidden_on' => 'immutable_date',
        ];
    }
}
