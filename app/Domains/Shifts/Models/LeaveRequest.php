<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Models;

use App\Domains\Organizations\Enums\LeaveKind;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Organizations\Trainers\TrainersTimeOff;
use App\Domains\Shifts\Enums\RequestStatus;
use App\Domains\Shifts\Events\LeaveAnswered;
use App\Domains\Shifts\Events\LeaveAsked;
use App\Domains\Shifts\Exceptions\ShiftRefused;
use App\Domains\Shifts\Policies\LeaveRequestPolicy;
use App\Domains\Shifts\Rota;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * Time off a staff member asks for (ADR 0085): one day or a range, both
 * included. Nothing on the rota changes until an owner or manager approves
 * it; then it becomes their time off, a trainer's with their Trainer hours,
 * which cancels the sessions booked on it.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $staff_id
 * @property LeaveKind|null $kind none once the gym is erased
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property string|null $reason
 * @property RequestStatus $status
 * @property int|null $answered_by_staff_id
 * @property CarbonImmutable|null $answered_at
 * @property string|null $answer_note
 */
#[UsePolicy(LeaveRequestPolicy::class)]
class LeaveRequest extends Model
{
    use BelongsToOrganization;

    /**
     * Ask for the days off.
     *
     * @throws ShiftRefused
     */
    public static function ask(Staff $staff, LeaveKind $kind, CarbonImmutable $startsOn, CarbonImmutable $endsOn, ?string $reason): self
    {
        return DB::transaction(function () use ($staff, $kind, $startsOn, $endsOn, $reason): self {
            $staff = Rota::lock($staff);
            $refusal = static::refusalToAsk($staff, $startsOn, $endsOn);

            if ($refusal !== null) {
                throw $refusal;
            }

            $request = new self;
            $request->forceFill([
                'organization_id' => $staff->organization_id,
                'staff_id' => $staff->id,
                'kind' => $kind,
                'starts_on' => $startsOn->toDateString(),
                'ends_on' => $endsOn->toDateString(),
                'reason' => self::tidy($reason),
                'status' => RequestStatus::Waiting,
            ])->save();

            LeaveAsked::dispatch($request);

            return $request;
        });
    }

    /**
     * Why the days can't be asked for, or null when they can.
     */
    public static function refusalToAsk(Staff $staff, CarbonImmutable $startsOn, CarbonImmutable $endsOn): ?ShiftRefused
    {
        $today = Organization::query()->findOrFail($staff->organization_id)->today();
        $isTrainer = $staff->role === StaffRole::Trainer;

        return match (true) {
            $staff->trashed() => ShiftRefused::staffArchived(),
            $endsOn->lessThan($startsOn) => ShiftRefused::datesOutOfOrder(),
            $startsOn->diffInDays($endsOn) >= StaffTimeOff::MOST_DAYS => ShiftRefused::timeOffTooLong(StaffTimeOff::MOST_DAYS),
            $isTrainer && $startsOn->toDateString() < $today->toDateString() => ShiftRefused::trainersTimeOffInThePast(),
            $startsOn->toDateString() < $today->subDays(StaffTimeOff::DAYS_BACK)->toDateString() => ShiftRefused::timeOffTooLongAgo(StaffTimeOff::DAYS_BACK),
            static::query()->where('staff_id', $staff->id)->waiting()
                ->where('starts_on', '<=', $endsOn->toDateString())->where('ends_on', '>=', $startsOn->toDateString())
                ->exists() => ShiftRefused::askedAlready(),
            default => null,
        };
    }

    /**
     * Give them the days off. What the days themselves don't allow any more,
     * such as a trainer's that have started, is refused as when it is added
     * by hand, and the request keeps waiting.
     *
     * @throws DomainException
     */
    public function approve(Staff $by, CarbonImmutable $now): void
    {
        $this->answer(RequestStatus::Approved, null, $by, $now, function (Staff $staff) use ($by, $now): void {
            $kind = $this->kind ?? LeaveKind::Other;

            $staff->role === StaffRole::Trainer
                ? app(TrainersTimeOff::class)->give($staff, $this->starts_on, $this->ends_on, $this->reason, $kind, $by, $now)
                : StaffTimeOff::add($staff, $this->starts_on, $this->ends_on, $this->reason, $by, $now, $kind, isTold: false);
        });
    }

    /**
     * @throws ShiftRefused
     */
    public function refuse(?string $note, Staff $by, CarbonImmutable $now): void
    {
        $this->answer(RequestStatus::Refused, $note, $by, $now, fn (Staff $staff): null => null);
    }

    /**
     * Take the request back, while nobody has answered it.
     *
     * @throws ShiftRefused
     */
    public function withdraw(): void
    {
        DB::transaction(function (): void {
            $this->lockWhileItWaits();
            $this->forceFill(['status' => RequestStatus::Withdrawn])->save();
        });
    }

    /**
     * @param  callable(Staff): mixed  $carryOut
     */
    private function answer(RequestStatus $status, ?string $note, Staff $by, CarbonImmutable $now, callable $carryOut): void
    {
        DB::transaction(function () use ($status, $note, $by, $now, $carryOut): void {
            $staff = $this->lockWhileItWaits();
            $carryOut($staff);

            $this->forceFill([
                'status' => $status,
                'answered_by_staff_id' => $by->id,
                'answered_at' => $now->utc(),
                'answer_note' => self::tidy($note),
            ])->save();

            $this->unsetRelations();

            LeaveAnswered::dispatch($this);
        });
    }

    /**
     * Hold the person's rota, so two managers can't answer at once.
     *
     * @throws ShiftRefused when it was answered or taken back
     */
    private function lockWhileItWaits(): Staff
    {
        $staff = Rota::lock($this->staff()->firstOrFail());
        $this->refresh();

        if ($this->status !== RequestStatus::Waiting) {
            throw ShiftRefused::noLongerWaiting();
        }

        return $staff;
    }

    private static function tidy(?string $text): ?string
    {
        return $text === null || trim($text) === '' ? null : trim($text);
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function waiting(Builder $query): void
    {
        $query->where('status', RequestStatus::Waiting);
    }

    /**
     * Their own, and those of the people they manage.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function seenBy(Builder $query, Staff $staff): void
    {
        $query->where(fn (Builder $query) => $query->where('staff_id', $staff->id)->orWhere(fn (Builder $query) => $query->toAnswerBy($staff)));
    }

    /**
     * Those the staff member may answer: an owner's everyone's, a manager's
     * of the staff they manage.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function toAnswerBy(Builder $query, Staff $staff): void
    {
        $query->whereIn('staff_id', Staff::query()->withTrashed()->managedBy($staff)->select('staff.id'));
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class)->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function answeredBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'answered_by_staff_id')->withTrashed();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'staff_id' => 'integer',
            'kind' => LeaveKind::class,
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'status' => RequestStatus::class,
            'answered_by_staff_id' => 'integer',
            'answered_at' => 'immutable_datetime',
        ];
    }
}
