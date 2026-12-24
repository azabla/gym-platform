<?php

namespace App\Http\Resources\V1;

use App\Domains\Billing\Balances\AgreementStanding;
use App\Domains\Billing\Balances\MembershipBalance;
use App\Domains\Billing\Balances\PartStanding;
use App\Domains\Billing\Enums\AgreementStatus;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * The parts agreed for a membership, training pack or class pass (ADR 0077),
 * as its responses show them in both apps. They are looked up here, in the
 * HTTP layer, because those domains don't depend on Billing.
 */
final class AgreedParts
{
    /**
     * Give each sale, all of one kind, its running agreement and how it
     * stands today, or null; one look for all of them. A cancelled sale has
     * nothing left to pay in parts.
     */
    public static function attachTo(Membership|TrainingPack|ClassPass ...$sales): void
    {
        $running = PaymentAgreement::runningForEach($sales);
        (new Collection(array_values($running)))->load('agreedBy.user');

        foreach ($sales as $sale) {
            ($running[$sale->id] ?? null)?->setRelation(match (true) {
                $sale instanceof TrainingPack => 'trainingPack',
                $sale instanceof ClassPass => 'classPass',
                default => 'membership',
            }, $sale);
        }

        $standings = $running === [] ? [] : PaymentAgreement::standingsOf($running, app(CurrentOrganization::class)->get()->today());

        foreach ($sales as $sale) {
            $agreement = $running[$sale->id] ?? null;
            $standing = $agreement === null ? null : $standings[$agreement->id];
            $counts = $standing !== null && $standing->status !== AgreementStatus::Ended;

            $sale->setRelation('agreement', $counts ? $agreement : null);
            $sale->setRelation('agreementStanding', $counts ? $standing : null);
        }
    }

    /**
     * The parts in order, none when none are agreed.
     *
     * @return list<array{number: int, due_on: string, amount: Money, owed: Money, status: string}>
     */
    public static function of(Membership|TrainingPack|ClassPass $sale): array
    {
        return array_map(fn (PartStanding $part): array => [
            'number' => $part->part->number,
            'due_on' => $part->part->due_on->toDateString(),
            'amount' => $part->part->amount,
            'owed' => $part->owed,
            'status' => $part->status->value,
        ], self::standingOf($sale)->parts ?? []);
    }

    /**
     * What to pay now: what is late or due today, or the next part;
     * everything owed when no parts are agreed.
     */
    public static function dueNowOn(Membership|TrainingPack|ClassPass $sale): ?Money
    {
        $standing = self::standingOf($sale);
        $balance = $sale->relationLoaded('balance') ? $sale->getRelation('balance') : null;

        if ($standing !== null) {
            return $standing->dueNow;
        }

        return $balance instanceof MembershipBalance ? $balance->balanceDue : null;
    }

    /**
     * The first part the member has still to pay, over everything they pay in
     * parts, with what it is for and what is due now on that; null when
     * there is none.
     *
     * @return array{for: string, membership_id: int|null, training_pack_id: int|null, class_pass_id: int|null, due_on: string, owed: Money, status: string, due_now: Money}|null
     */
    public static function nextOf(Member $member, CarbonImmutable $today): ?array
    {
        $agreements = PaymentAgreement::query()->running()->whereBelongsTo($member)->orderBy('id')->get()->keyBy('id')->all();
        $first = null;

        foreach (PaymentAgreement::standingsOf($agreements, $today) as $id => $standing) {
            $next = $standing->nextPart();

            if ($next !== null && ($first === null || $next->part->due_on->lessThan($first['next']->part->due_on))) {
                $first = ['next' => $next, 'agreement' => $agreements[$id], 'due_now' => $standing->dueNow];
            }
        }

        return $first === null ? null : [
            'for' => $first['agreement']->saleName(),
            'membership_id' => $first['agreement']->membership_id,
            'training_pack_id' => $first['agreement']->training_pack_id,
            'class_pass_id' => $first['agreement']->class_pass_id,
            'due_on' => $first['next']->part->due_on->toDateString(),
            'owed' => $first['next']->owed,
            'status' => $first['next']->status->value,
            'due_now' => $first['due_now'],
        ];
    }

    /**
     * The agreement as staff see it, or null when no parts are agreed.
     *
     * @return array{id: int, status: string, late: Money, agreed_on: string, agreed_by: array{id: int, name: string}, note: string|null}|null
     */
    public static function agreementOn(Membership|TrainingPack|ClassPass $sale): ?array
    {
        $agreement = $sale->relationLoaded('agreement') ? $sale->getRelation('agreement') : null;
        $standing = self::standingOf($sale);

        if (! $agreement instanceof PaymentAgreement || $standing === null) {
            return null;
        }

        return [
            'id' => $agreement->id,
            'status' => $standing->status->value,
            'late' => $standing->late,
            'agreed_on' => $agreement->agreed_on->toDateString(),
            'agreed_by' => ['id' => $agreement->agreed_by_staff_id, 'name' => (string) $agreement->agreedBy?->user?->name],
            'note' => $agreement->note,
        ];
    }

    private static function standingOf(Membership|TrainingPack|ClassPass $sale): ?AgreementStanding
    {
        $standing = $sale->relationLoaded('agreementStanding') ? $sale->getRelation('agreementStanding') : null;

        return $standing instanceof AgreementStanding ? $standing : null;
    }
}
