<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Models;

use App\Casts\AsMoney;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Payroll\Enums\PayLineKind;
use App\Domains\Payroll\Sheets\SheetLine;
use App\Domains\Shared\Money\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line kept on someone's pay for a month (ADR 0080): what a person decided
 * or typed and, once approved, everything else it comes to. Written only by
 * MonthPay.
 *
 * @property int $id
 * @property int $month_pay_id
 * @property PayLineKind $kind
 * @property Money $amount
 * @property int|null $suggested_minor
 * @property bool $is_taxed
 * @property array<string, int|string> $details
 * @property string|null $note
 * @property int|null $by_staff_id
 */
class MonthPayLine extends Model
{
    use BelongsToOrganization;

    /**
     * As it counts on the pay sheet.
     */
    public function onSheet(): SheetLine
    {
        return new SheetLine($this->kind, $this->amount, $this->details, $this->is_taxed, $this->note, $this->id);
    }

    /** @return BelongsTo<Staff, $this> */
    public function by(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'by_staff_id')->withTrashed();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'month_pay_id' => 'integer',
            'kind' => PayLineKind::class,
            'amount' => AsMoney::class.':amount_minor,currency',
            'suggested_minor' => 'integer',
            'is_taxed' => 'boolean',
            'details' => 'array',
            'by_staff_id' => 'integer',
        ];
    }
}
