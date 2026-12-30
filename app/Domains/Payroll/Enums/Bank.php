<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Enums;

/**
 * The banks staff are paid at (ADR 0086). Another one is typed by its name.
 */
enum Bank: string
{
    case Cbe = 'cbe';
    case Abay = 'abay';
    case Abyssinia = 'abyssinia';
    case Addis = 'addis';
    case Ahadu = 'ahadu';
    case Amhara = 'amhara';
    case Awash = 'awash';
    case Berhan = 'berhan';
    case Bunna = 'bunna';
    case Coop = 'coop';
    case Dashen = 'dashen';
    case Enat = 'enat';
    case Gadaa = 'gadaa';
    case Global = 'global';
    case Goh = 'goh';
    case Hibret = 'hibret';
    case Hijra = 'hijra';
    case Lion = 'lion';
    case Nib = 'nib';
    case Oromia = 'oromia';
    case Rammis = 'rammis';
    case Shabelle = 'shabelle';
    case Sidama = 'sidama';
    case Siinqee = 'siinqee';
    case Tsehay = 'tsehay';
    case Wegagen = 'wegagen';
    case Zamzam = 'zamzam';
    case Zemen = 'zemen';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Cbe => 'Commercial Bank of Ethiopia',
            self::Abay => 'Abay Bank',
            self::Abyssinia => 'Bank of Abyssinia',
            self::Addis => 'Addis International Bank',
            self::Ahadu => 'Ahadu Bank',
            self::Amhara => 'Amhara Bank',
            self::Awash => 'Awash Bank',
            self::Berhan => 'Berhan Bank',
            self::Bunna => 'Bunna Bank',
            self::Coop => 'Cooperative Bank of Oromia',
            self::Dashen => 'Dashen Bank',
            self::Enat => 'Enat Bank',
            self::Gadaa => 'Gadaa Bank',
            self::Global => 'Global Bank Ethiopia',
            self::Goh => 'Goh Betoch Bank',
            self::Hibret => 'Hibret Bank',
            self::Hijra => 'Hijra Bank',
            self::Lion => 'Lion International Bank',
            self::Nib => 'Nib International Bank',
            self::Oromia => 'Oromia Bank',
            self::Rammis => 'Rammis Bank',
            self::Shabelle => 'Shabelle Bank',
            self::Sidama => 'Sidama Bank',
            self::Siinqee => 'Siinqee Bank',
            self::Tsehay => 'Tsehay Bank',
            self::Wegagen => 'Wegagen Bank',
            self::Zamzam => 'ZamZam Bank',
            self::Zemen => 'Zemen Bank',
            self::Other => 'Another bank',
        };
    }
}
