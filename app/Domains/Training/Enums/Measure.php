<?php

declare(strict_types=1);

namespace App\Domains\Training\Enums;

/**
 * What a measurement can hold (ADR 0074): each a column of `measurements`,
 * metric, in tenths but for the heart rate, within limits no body falls
 * outside of.
 */
enum Measure: string
{
    case Weight = 'weight';
    case Height = 'height';
    case BodyFat = 'body_fat';
    case MuscleMass = 'muscle_mass';
    case Waist = 'waist';
    case Chest = 'chest';
    case Hips = 'hips';
    case Arm = 'arm';
    case Thigh = 'thigh';
    case RestingHeartRate = 'resting_heart_rate';

    public function label(): string
    {
        return match ($this) {
            self::Weight => 'Weight',
            self::Height => 'Height',
            self::BodyFat => 'Body fat',
            self::MuscleMass => 'Muscle mass',
            self::Waist => 'Waist',
            self::Chest => 'Chest',
            self::Hips => 'Hips',
            self::Arm => 'Arm',
            self::Thigh => 'Thigh',
            self::RestingHeartRate => 'Resting heart rate',
        };
    }

    /**
     * kg, cm, % or bpm.
     */
    public function unit(): string
    {
        return match ($this) {
            self::Weight, self::MuscleMass => 'kg',
            self::BodyFat => '%',
            self::RestingHeartRate => 'bpm',
            default => 'cm',
        };
    }

    public function least(): float
    {
        return match ($this) {
            self::Weight => 20,
            self::Height => 50,
            self::BodyFat => 2,
            self::MuscleMass => 5,
            self::Waist => 30,
            self::Chest, self::Hips => 40,
            self::Arm => 10,
            self::Thigh => 20,
            self::RestingHeartRate => 25,
        };
    }

    public function most(): float
    {
        return match ($this) {
            self::Weight => 400,
            self::Height => 250,
            self::BodyFat => 75,
            self::MuscleMass => 200,
            self::Waist, self::Chest, self::Hips => 250,
            self::Arm => 100,
            self::Thigh => 150,
            self::RestingHeartRate => 220,
        };
    }

    /**
     * Whole beats for the heart rate, tenths for the rest.
     */
    public function decimals(): int
    {
        return $this === self::RestingHeartRate ? 0 : 1;
    }

    /**
     * "75.4 kg", "18 %", "62 bpm".
     */
    public function format(float $value): string
    {
        return number_format($value, $this->decimals()).' '.$this->unit();
    }
}
