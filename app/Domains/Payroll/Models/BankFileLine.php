<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Models;

use App\Casts\AsMoney;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One transfer in a bank file (ADR 0086), to the account as it was when the
 * file was made. Written only by BankFile and MonthPay. A line not released
 * holds its pay, so it goes in no other file.
 *
 * @property int $id
 * @property int $bank_file_id
 * @property int $month_pay_id
 * @property Money $amount
 * @property string $holder_name
 * @property string|null $number
 * @property string $last_four
 * @property CarbonImmutable|null $released_at
 * @property-read MonthPay $pay
 * @property-read BankFile $file
 */
#[Hidden(['number'])]
class BankFileLine extends Model
{
    use BelongsToOrganization;

    /**
     * Which of these months of pay a bank file holds.
     *
     * @param  list<int>  $payIds
     * @return list<int>
     */
    public static function holding(array $payIds): array
    {
        return array_values(self::query()->held()->whereIn('month_pay_id', $payIds)->pluck('month_pay_id')->map(fn (mixed $id): int => (int) $id)->all());
    }

    /**
     * The staff whose pay of the month waits in a bank file not marked paid
     * yet.
     *
     * @return list<int>
     */
    public static function staffWaitingIn(CarbonImmutable $month): array
    {
        return array_values(MonthPay::query()
            ->where('month', $month->startOfMonth()->toDateString())
            ->whereNull('paid_at')
            ->whereIn('id', self::query()->held()->select('month_pay_id'))
            ->pluck('staff_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
    }

    /**
     * Lines still holding their pay.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function held(Builder $query): void
    {
        $query->whereNull('released_at');
    }

    /** @return BelongsTo<MonthPay, $this> */
    public function pay(): BelongsTo
    {
        return $this->belongsTo(MonthPay::class, 'month_pay_id');
    }

    /** @return BelongsTo<BankFile, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(BankFile::class, 'bank_file_id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'bank_file_id' => 'integer',
            'month_pay_id' => 'integer',
            'amount' => AsMoney::class.':amount_minor,currency',
            'number' => 'encrypted',
            'released_at' => 'immutable_datetime',
        ];
    }
}
