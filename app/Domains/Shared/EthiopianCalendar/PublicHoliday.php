<?php

declare(strict_types=1);

namespace App\Domains\Shared\EthiopianCalendar;

/**
 * Ethiopia's public holidays (ADR 0051): some on a fixed Ethiopian date,
 * some on a fixed Gregorian one, Siklet and Fasika by the Orthodox Easter
 * rule, and the Islamic ones on the day announced, as the moon decides.
 */
enum PublicHoliday: string
{
    case Genna = 'genna';
    case Timket = 'timket';
    case Adwa = 'adwa';
    case Siklet = 'siklet';
    case Fasika = 'fasika';
    case LabourDay = 'labour_day';
    case PatriotsVictory = 'patriots_victory';
    case DergDownfall = 'derg_downfall';
    case Enkutatash = 'enkutatash';
    case Meskel = 'meskel';
    case EidAlFitr = 'eid_al_fitr';
    case EidAlAdha = 'eid_al_adha';
    case Mawlid = 'mawlid';

    /**
     * The name in English; the panel translates it.
     */
    public function label(): string
    {
        return match ($this) {
            self::Genna => 'Genna (Christmas)',
            self::Timket => 'Timket (Epiphany)',
            self::Adwa => 'Adwa Victory Day',
            self::Siklet => 'Siklet (Good Friday)',
            self::Fasika => 'Fasika (Easter)',
            self::LabourDay => 'Labour Day',
            self::PatriotsVictory => 'Patriots\' Victory Day',
            self::DergDownfall => 'Downfall of the Derg',
            self::Enkutatash => 'Enkutatash (New Year)',
            self::Meskel => 'Meskel',
            self::EidAlFitr => 'Eid al-Fitr',
            self::EidAlAdha => 'Eid al-Adha (Arefa)',
            self::Mawlid => 'Mawlid',
        };
    }

    /**
     * Whether its date is announced each year rather than worked out.
     */
    public function isAnnounced(): bool
    {
        return in_array($this, self::announced(), true);
    }

    /**
     * The holidays whose dates are announced, as the moon decides.
     *
     * @return list<self>
     */
    public static function announced(): array
    {
        return [self::EidAlFitr, self::EidAlAdha, self::Mawlid];
    }
}
