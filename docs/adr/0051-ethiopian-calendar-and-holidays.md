# ADR 0051: The Ethiopian calendar and holidays

- **Status:** Accepted
- **Date:** 2026-11-30

## Context

The staff panel already shows dates in the Ethiopian calendar for staff reading Amharic, with the Gregorian date beside them (ADR 0041). But every date was still typed in a Gregorian picker, with only a hint of the Ethiopian date under it.

Closures could repeat every year on the same Ethiopian date (ADR 0039), but each gym had to add every holiday by hand. Fasika and the Eids, which move, had to be added again each year.

## Decision

### Typing dates

- **The picker.** The staff panel's date fields use the panel's own `App\Filament\Staff\Support\Forms\DatePicker`. It is Filament's picker, but for staff reading Amharic it opens the Ethiopian calendar: a month grid laid out by weekday, the 13 months (Pagumē with its 5 or 6 days) and the year, with the gym's today marked, days outside the field's limits greyed out, and Today and Clear buttons. The field reads "ኅዳር 21, 2019", the Gregorian date shown under the grid.
- **The conversion.** It is worked out in the browser through day numbers, exactly as `EthiopianDate` does on the server. A test runs the browser code in Node against `EthiopianDate` and is skipped where Node isn't installed (CI's PHP job).
- **Nothing else changes.** The field's value stays a Gregorian `YYYY-MM-DD`, so every rule on it ("not in the future", "after the start") works as before.
- **The hint flips.** Under the Ethiopian picker, the hint (`Dates::otherCalendarHint()`) shows the Gregorian date as the panel writes it beside Ethiopian ones, such as "30/11/2026".
- **In English** the picker stays Filament's Gregorian one. The admin panel is English and unchanged.
- **New date fields.** They must use the panel's `DatePicker`, not Filament's.

### The holidays

`App\Domains\Shared\EthiopianCalendar\Holidays` gives the public holidays between two days. It is plain PHP, as the Shared kernel must be.

| Kind | Holidays | How the date is found |
|---|---|---|
| Ethiopian date | Enkutatash (Meskerem 1), Meskel (Meskerem 17), Timket (Ter 11) | Moves a day after an Ethiopian leap year, as the gyms keep it |
| Gregorian date | Genna (7 January), Adwa (2 March), Labour Day (1 May), Patriots' Victory (5 May), Downfall of the Derg (28 May) | Same date every year |
| Orthodox | Fasika and Siklet (two days before) | The Julian Easter rule, moved 13 days to the Gregorian calendar (1900–2099) |
| Islamic | Eid al-Fitr, Eid al-Adha (Arefa), Mawlid | From `announced_holidays` |

- **The Islamic dates.** `announced_holidays` (model `AnnouncedHoliday`, platform-wide, not a gym's) is seeded with the expected dates to 2030. Platform admins correct or add them under **Holidays** in the admin panel when the day is announced, one date a holiday a year.
- **One list.** `AnnouncedHoliday::holidaysBetween()` joins the worked-out holidays and the announced ones.
- **Names.** Each holiday (`PublicHoliday`) has an English name, with its Amharic in `lang/am.json`.

### Using them

- **Add holidays on Closures:**
  - **The checklist.** It lists the holidays in the next 12 months with both dates.
  - **The choices.** The owner or manager ticks the ones their branches close for, closed all day or open other hours.
  - **What it creates.** Each becomes an ordinary `BranchClosure`, named in the gym's message language, so the door, opening hours and members' messages work as for any closure (ADRs 0037 and 0039). A branch already closed that day is skipped and counted.
- **Coming holidays elsewhere:**
  - the Closures page names the next three;
  - the door screen says when tomorrow is one;
  - the staff API gives them as `GET holidays?from=&to=` (a year at most, named in the staff member's language, with the Ethiopian date).

## Consequences

- **Dates in Amharic.** Staff reading Amharic type dates as they think of them. What is stored and checked doesn't change.
- **Holidays in a few clicks.** Owners close for a year's holidays at once, and the moving ones are already dated.
- **The Eids need a person.** Their dates are expected, not certain, until an admin corrects them; closures already added keep the date they were added with.
- **Easter after 2099.** Fasika's 13-day shift holds until 2099, and needs a change before then.

### Deferred

- Telling gyms when an admin moves an Eid they already closed for.
- Regional holidays, and the members app showing holidays.
