<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Models;

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\LogsMoneyChanges;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Discount\Discount;
use App\Domains\Shared\Discount\Exceptions\InvalidDiscount;
use Illuminate\Database\Eloquent\Model;

/**
 * What a gym gives for bringing a friend (ADR 0076), set by its owners: the
 * member's reward and the friend's welcome, each a discount as staff type
 * it ("10%" or "300"), or none. With neither, refer a friend is off. The
 * terms on the day a code is given are the ones that count.
 *
 * @property int $id
 * @property int $organization_id
 * @property string|null $reward
 * @property string|null $welcome
 */
class ReferralTerms extends Model
{
    use BelongsToOrganization, LogsMoneyChanges;

    protected $table = 'referral_terms';

    /**
     * The gym's terms, off when its owners never set any.
     */
    public static function of(Organization $gym): self
    {
        return self::query()->where('organization_id', $gym->id)->first()
            ?? (new self)->forceFill(['organization_id' => $gym->id]);
    }

    /**
     * Set what each side gets, blank for nothing.
     *
     * @throws InvalidDiscount when either can't be read
     */
    public function set(?string $reward, ?string $welcome): void
    {
        $this->forceFill(['reward' => self::tidy($reward), 'welcome' => self::tidy($welcome)])->save();
    }

    /**
     * Whether the current gym gives anything for it, and its platform plan
     * still includes offers (ADR 0081).
     */
    public function areOn(): bool
    {
        return ($this->reward !== null || $this->welcome !== null) && app(Packages::class)->includes(Feature::Offers);
    }

    protected function moneyChangeAction(): ActivityAction
    {
        return ActivityAction::ReferralTermsSet;
    }

    /**
     * @return array<string, string|null>|null
     */
    protected function moneyChangeDetails(bool $created): ?array
    {
        if (! $created && ! $this->wasChanged(['reward', 'welcome'])) {
            return null;
        }

        return ['reward' => $this->reward, 'welcome' => $this->welcome];
    }

    private static function tidy(?string $discount): ?string
    {
        if (blank($discount)) {
            return null;
        }

        Discount::parse(trim((string) $discount), '');

        return trim((string) $discount);
    }
}
