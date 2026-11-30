<?php

declare(strict_types=1);

namespace App\Filament\Staff\Support\Forms;

use App\Domains\Shared\EthiopianCalendar\EthiopianDate;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\DatePicker as FilamentDatePicker;

/**
 * The staff panel's date picker (ADR 0051): Filament's, but for staff reading
 * Amharic it is drawn as the Ethiopian calendar, a day, one of the 13 months
 * and a year, worked out in the browser. Its value stays a Gregorian
 * "YYYY-MM-DD", so every rule on it works as before.
 */
class DatePicker extends FilamentDatePicker
{
    /** How many years back and ahead of this year the year list goes. */
    private const YEARS_BACK = 100;

    private const YEARS_AHEAD = 5;

    private const AMHARIC_MONTHS = [
        1 => 'መስከረም', 2 => 'ጥቅምት', 3 => 'ኅዳር', 4 => 'ታኅሣሥ', 5 => 'ጥር', 6 => 'የካቲት',
        7 => 'መጋቢት', 8 => 'ሚያዝያ', 9 => 'ግንቦት', 10 => 'ሰኔ', 11 => 'ሐምሌ', 12 => 'ነሐሴ', 13 => 'ጳጉሜን',
    ];

    public function isEthiopian(): bool
    {
        return app()->getLocale() === 'am' && ! $this->hasTime();
    }

    public function toEmbeddedHtml(): string
    {
        if (! $this->isEthiopian()) {
            return parent::toEmbeddedHtml();
        }

        $thisYear = EthiopianDate::fromGregorian(CarbonImmutable::now()->toDateString())->year;
        $years = range($thisYear + self::YEARS_AHEAD, $thisYear - self::YEARS_BACK);
        $disabled = $this->isDisabled() || $this->isReadOnly() ? ' disabled' : '';
        $entangle = $this->applyStateBindingModifiers("\$entangle('{$this->getStatePath()}')");
        $select = 'class="fi-select-input" style="width: auto;"'.$disabled;

        ob_start(); ?>
            <div
                class="fi-fo-ethiopian-date-picker"
                x-data="{
                    state: $wire.<?= e($entangle) ?>,
                    year: null, month: null, day: null,
                    init() {
                        this.read()
                        this.$watch('state', () => this.read())
                    },
                    read() {
                        if (! this.state) { this.year = this.month = this.day = null; return }
                        const [year, month, day] = <?= e(self::script()) ?>.toEthiopian(String(this.state).substring(0, 10))
                        this.year = year; this.month = month; this.day = day
                    },
                    daysInMonth() {
                        return Number(this.month) === 13 ? (Number(this.year) % 4 === 3 ? 6 : 5) : 30
                    },
                    write() {
                        if (! this.year || ! this.month || ! this.day) { return }
                        if (Number(this.day) > this.daysInMonth()) { this.day = this.daysInMonth() }
                        this.state = <?= e(self::script()) ?>.toGregorian(Number(this.year), Number(this.month), Number(this.day))
                    },
                }"
                style="display: flex; gap: .5rem; flex-wrap: wrap;"
            >
                <div class="fi-input-wrp">
                    <select id="<?= e($this->getId()) ?>" aria-label="ቀን" x-model.number="day" x-on:change="write()" <?= $select ?>>
                        <option value=""></option>
                        <template x-for="d in daysInMonth()" x-bind:key="d">
                            <option x-bind:value="d" x-text="d" x-bind:selected="Number(day) === d"></option>
                        </template>
                    </select>
                </div>
                <div class="fi-input-wrp"><select aria-label="ወር" x-model.number="month" x-on:change="write()" <?= $select ?>>
                    <option value=""></option>
                    <?php foreach (self::AMHARIC_MONTHS as $number => $name) { ?>
                        <option value="<?= $number ?>"><?= e($name) ?></option>
                    <?php } ?>
                </select></div>
                <div class="fi-input-wrp"><select aria-label="ዓመት" x-model.number="year" x-on:change="write()" <?= $select ?>>
                    <option value=""></option>
                    <?php foreach ($years as $year) { ?>
                        <option value="<?= $year ?>"><?= $year ?></option>
                    <?php } ?>
                </select></div>
            </div>
        <?php

        return (string) ob_get_clean();
    }

    /**
     * The conversion between the calendars in JavaScript, through day numbers
     * exactly as EthiopianDate does in PHP: an object with toEthiopian("YYYY-MM-DD")
     * and toGregorian(year, month, day).
     */
    public static function script(): string
    {
        return <<<'JS'
            (() => {
                const epoch = 1724221
                const startOfYear = (year) => 365 * (year - 1) + Math.floor(year / 4)
                const dayNumber = (year, month, day) => {
                    const a = Math.floor((14 - month) / 12), y = year + 4800 - a, m = month + 12 * a - 3
                    return day + Math.floor((153 * m + 2) / 5) + 365 * y + Math.floor(y / 4) - Math.floor(y / 100) + Math.floor(y / 400) - 32045
                }
                const pad = (n, size) => String(n).padStart(size, '0')
                return {
                    toEthiopian(date) {
                        const [y, m, d] = date.split('-').map(Number)
                        const offset = dayNumber(y, m, d) - epoch
                        let year = Math.floor(offset * 4 / 1461) + 1
                        while (startOfYear(year) > offset) { year-- }
                        while (startOfYear(year + 1) <= offset) { year++ }
                        const dayOfYear = offset - startOfYear(year)
                        return [year, Math.floor(dayOfYear / 30) + 1, dayOfYear % 30 + 1]
                    },
                    toGregorian(year, month, day) {
                        const n = epoch + startOfYear(year) + 30 * (month - 1) + day - 1
                        const a = n + 32044, b = Math.floor((4 * a + 3) / 146097), c = a - Math.floor(146097 * b / 4)
                        const d = Math.floor((4 * c + 3) / 1461), e = c - Math.floor(1461 * d / 4), m = Math.floor((5 * e + 2) / 153)
                        return pad(100 * b + d - 4800 + Math.floor(m / 10), 4) + '-' + pad(m + 3 - 12 * Math.floor(m / 10), 2) + '-' + pad(e - Math.floor((153 * m + 2) / 5) + 1, 2)
                    },
                }
            })()
            JS;
    }
}
