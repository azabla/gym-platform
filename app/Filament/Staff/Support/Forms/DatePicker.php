<?php

declare(strict_types=1);

namespace App\Filament\Staff\Support\Forms;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Dates\ReadableDate;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker as FilamentDatePicker;
use Filament\Support\Enums\VerticalAlignment;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Js;

use function Filament\Support\generate_icon_html;

/**
 * The staff panel's date picker (ADR 0051): Filament's, but for staff reading
 * Amharic it is drawn as the Ethiopian calendar, a month of 30 days (Pagumē's
 * 5 or 6) laid out by weekday, opened from the field like Filament's own and
 * worked out in the browser. Its value stays a Gregorian "YYYY-MM-DD", so every
 * rule on it works as before.
 */
class DatePicker extends FilamentDatePicker
{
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

        $id = $this->getId();
        $isLocked = $this->isDisabled() || $this->isReadOnly();
        $minDate = $this->getDateLimitForInput($this->getMinDate());
        $maxDate = $this->getDateLimitForInput($this->getMaxDate(), isMaximum: true);
        $firstDayOfWeek = $this->getFirstDayOfWeek();
        $label = $this->getLabel();
        $labelText = $label instanceof Htmlable ? strip_tags($label->toHtml()) : (string) $label;

        /** Weekday headers, from the panel's first day of the week (ISO 1 Monday to 7 Sunday). */
        $weekdays = array_map(
            fn (int $offset): string => ReadableDate::weekday(($firstDayOfWeek + $offset - 1) % 7 + 1, 'am'),
            range(0, 6),
        );

        $config = Js::from([
            'firstDayOfWeek' => $firstDayOfWeek,
            'maxDate' => $maxDate === null ? null : substr($maxDate, 0, 10),
            'minDate' => $minDate === null ? null : substr($minDate, 0, 10),
            'months' => self::AMHARIC_MONTHS,
            'today' => $this->gymToday(),
        ]);
        $entangle = $this->applyStateBindingModifiers("\$entangle('{$this->getStatePath()}')");
        $chevronStart = generate_icon_html(Heroicon::ChevronLeft)?->toHtml() ?? '‹';
        $chevronEnd = generate_icon_html(Heroicon::ChevronRight)?->toHtml() ?? '›';
        $navigationButton = 'style="display: inline-flex; padding: .25rem; border-radius: .5rem;" class="fi-ethiopian-date-picker-nav"';

        ob_start(); ?>
            <div
                x-data="{
                    ...<?= e(self::alpineComponent()) ?>(<?= e($config) ?>),
                    state: $wire.<?= e($entangle) ?>,
                }"
                wire:ignore
                wire:key="<?= e($this->getLivewireKey()) ?>.ethiopian.<?= md5(serialize([$isLocked, $minDate, $maxDate])) ?>"
                x-on:click.outside="close()"
                x-on:keydown.escape="if (isOpen) { $event.preventDefault(); $event.stopPropagation(); close(true) }"
                style="position: relative; width: 100%;"
            >
                <input
                    x-ref="button"
                    id="<?= e($id) ?>"
                    type="text"
                    readonly
                    role="combobox"
                    aria-haspopup="dialog"
                    aria-controls="<?= e($id) ?>-panel"
                    x-bind:aria-expanded="isOpen.toString()"
                    x-bind:value="displayText()"
                    placeholder="<?= e($this->getPlaceholder() ?? 'ቀን ይምረጡ') ?>"
                    class="fi-fo-date-time-picker-trigger fi-fo-date-time-picker-display-text-input"
                    <?php if ($isLocked) { ?>
                        disabled
                    <?php } else { ?>
                        x-on:click="toggle()"
                        x-on:keydown.enter.prevent="toggle()"
                        x-on:keydown.arrow-down.prevent="open()"
                        x-on:keydown.backspace.prevent="clear()"
                        x-on:keydown.delete.prevent="clear()"
                    <?php } ?>
                    style="cursor: <?= $isLocked ? 'default' : 'pointer' ?>;"
                />

                <div
                    x-ref="panel"
                    id="<?= e($id) ?>-panel"
                    role="dialog"
                    aria-label="<?= e($labelText) ?>"
                    x-cloak
                    x-show="isOpen"
                    x-transition.opacity.duration.100ms
                    class="fi-fo-date-time-picker-panel"
                    style="min-width: 18rem; margin-top: .5rem;"
                >
                    <div class="fi-fo-date-time-picker-panel-header">
                        <button type="button" aria-label="ያለፈው ወር" x-on:click="previousMonth()" <?= $navigationButton ?>><?= $chevronStart ?></button>
                        <select aria-label="ወር" x-model.number="viewMonth" class="fi-fo-date-time-picker-month-select">
                            <?php foreach (self::AMHARIC_MONTHS as $number => $name) { ?>
                                <option value="<?= $number ?>"><?= e($name) ?></option>
                            <?php } ?>
                        </select>
                        <input type="number" inputmode="numeric" aria-label="ዓመት" x-model.number.debounce="viewYear" class="fi-fo-date-time-picker-year-input" />
                        <button type="button" aria-label="የሚቀጥለው ወር" x-on:click="nextMonth()" <?= $navigationButton ?>><?= $chevronEnd ?></button>
                    </div>

                    <div role="grid" class="fi-fo-date-time-picker-calendar">
                        <div role="row" class="fi-fo-date-time-picker-calendar-header">
                            <?php foreach ($weekdays as $weekday) { ?>
                                <div role="columnheader" aria-label="<?= e($weekday) ?>" class="fi-fo-date-time-picker-calendar-header-day"><?= e(mb_substr($weekday, 0, 2)) ?></div>
                            <?php } ?>
                        </div>
                        <template x-for="(week, weekIndex) in weeks()" x-bind:key="viewYear + '-' + viewMonth + '-' + weekIndex">
                            <div role="row" class="fi-fo-date-time-picker-calendar-week">
                                <template x-for="(day, dayIndex) in week" x-bind:key="dayIndex">
                                    <div
                                        role="gridcell"
                                        x-text="day"
                                        x-bind:tabindex="day && ! isDisabled(day) ? 0 : null"
                                        x-bind:aria-selected="day && isSelected(day) ? 'true' : 'false'"
                                        x-bind:aria-current="day && isToday(day) ? 'date' : null"
                                        x-bind:aria-disabled="day && isDisabled(day) ? 'true' : 'false'"
                                        x-on:click="day && select(day)"
                                        x-on:keydown.enter.prevent="day && select(day)"
                                        x-on:keydown.space.prevent="day && select(day)"
                                        x-bind:class="{
                                            'fi-fo-date-time-picker-calendar-day': day,
                                            'fi-fo-date-time-picker-calendar-day-today': day && isToday(day),
                                            'fi-selected': day && isSelected(day),
                                            'fi-disabled': day && isDisabled(day),
                                        }"
                                    ></div>
                                </template>
                            </div>
                        </template>
                    </div>

                    <div style="display: flex; justify-content: space-between; align-items: center; gap: .75rem; margin-top: .75rem; padding-top: .75rem; border-top: 1px solid rgb(127 127 127 / .15); font-size: .875rem;">
                        <span x-text="gregorianOfSelection()" style="color: rgb(107 114 128);"></span>
                        <span style="display: flex; gap: .75rem;">
                            <button type="button" x-show="state" x-on:click="clear()" style="color: rgb(107 114 128);">ባዶ አድርግ</button>
                            <button type="button" x-show="! isDisabledDate(config.today)" x-on:click="selectToday()" class="fi-link fi-color-primary" style="font-weight: 600; color: var(--primary-600);">ዛሬ</button>
                        </span>
                    </div>
                </div>
            </div>
        <?php

        return $this->wrapEmbeddedHtml(
            $this->wrapInputHtml(
                (string) ob_get_clean(),
                attributes: $this->getExtraAttributeBag()->class(['fi-fo-date-time-picker', 'fi-fo-ethiopian-date-picker']),
            ),
            inlineLabelVerticalAlignment: VerticalAlignment::Center,
        );
    }

    /**
     * The gym's today, so "today" in the calendar is the gym's date, not the
     * server's or the browser's.
     */
    private function gymToday(): string
    {
        $gym = Filament::getTenant();

        return $gym instanceof Organization ? $gym->today()->toDateString() : CarbonImmutable::today()->toDateString();
    }

    /**
     * The calendar's Alpine component, a function of its config: the month
     * shown, the weeks laid out by weekday, and choosing a day, which writes
     * the Gregorian date to `state`.
     */
    private static function alpineComponent(): string
    {
        $calendar = self::script();

        return <<<JS
            ((config) => {
                const calendar = {$calendar}
                const weekdayOf = (date) => new Date(date + 'T00:00:00Z').getUTCDay() || 7
                return {
                    config,
                    isOpen: false,
                    viewYear: null,
                    viewMonth: null,
                    init() {
                        this.showSelectedMonth()
                        this.\$watch('state', () => this.isOpen || this.showSelectedMonth())
                        this.\$watch('viewYear', (year) => { if (! Number.isInteger(year) || year < 1) { this.viewYear = calendar.toEthiopian(config.today)[0] } })
                    },
                    selected() {
                        return this.state ? calendar.toEthiopian(String(this.state).substring(0, 10)) : null
                    },
                    showSelectedMonth() {
                        const [year, month] = this.selected() ?? calendar.toEthiopian(config.today)
                        this.viewYear = year
                        this.viewMonth = month
                    },
                    daysInMonth() {
                        return this.viewMonth === 13 ? (this.viewYear % 4 === 3 ? 6 : 5) : 30
                    },
                    dateOf(day) {
                        return calendar.toGregorian(this.viewYear, this.viewMonth, day)
                    },
                    weeks() {
                        if (! this.viewYear || ! this.viewMonth) { return [] }
                        const blanks = (weekdayOf(this.dateOf(1)) - config.firstDayOfWeek + 7) % 7
                        const cells = [...Array(blanks).fill(null), ...Array.from({ length: this.daysInMonth() }, (_, i) => i + 1)]
                        while (cells.length % 7) { cells.push(null) }
                        return Array.from({ length: cells.length / 7 }, (_, i) => cells.slice(i * 7, i * 7 + 7))
                    },
                    isSelected(day) {
                        const selected = this.selected()
                        return selected !== null && selected[0] === this.viewYear && selected[1] === this.viewMonth && selected[2] === day
                    },
                    isToday(day) {
                        return this.dateOf(day) === config.today
                    },
                    isDisabledDate(date) {
                        return (config.minDate !== null && date < config.minDate) || (config.maxDate !== null && date > config.maxDate)
                    },
                    isDisabled(day) {
                        return this.isDisabledDate(this.dateOf(day))
                    },
                    previousMonth() {
                        if (this.viewMonth === 1) { this.viewMonth = 13; this.viewYear-- } else { this.viewMonth-- }
                    },
                    nextMonth() {
                        if (this.viewMonth === 13) { this.viewMonth = 1; this.viewYear++ } else { this.viewMonth++ }
                    },
                    select(day) {
                        if (this.isDisabled(day)) { return }
                        this.state = this.dateOf(day)
                        this.close(true)
                    },
                    selectToday() {
                        this.state = config.today
                        this.close(true)
                    },
                    clear() {
                        this.state = null
                        this.close(true)
                    },
                    open() {
                        this.showSelectedMonth()
                        this.isOpen = true
                    },
                    close(focusField = false) {
                        if (! this.isOpen) { return }
                        this.isOpen = false
                        if (focusField) { this.\$refs.button.focus() }
                    },
                    toggle() {
                        this.isOpen ? this.close() : this.open()
                    },
                    displayText() {
                        const selected = this.selected()
                        return selected ? config.months[selected[1]] + ' ' + selected[2] + ', ' + selected[0] : ''
                    },
                    gregorianOfSelection() {
                        if (! this.state) { return '' }
                        const [year, month, day] = String(this.state).substring(0, 10).split('-')
                        return day + '/' + month + '/' + year
                    },
                }
            })
            JS;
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
