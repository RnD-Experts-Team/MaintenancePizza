<?php

namespace App\Enums;

/** What a store is supplied with (docs/MAINTENANCE.md §8), in the order shown. */
enum Utility: string
{
    case Internet = 'internet';
    case Water = 'water';
    case Gas = 'gas';
    case Power = 'power';
    case Waste = 'waste';

    public function label(): string
    {
        return match ($this) {
            self::Internet => 'Internet',
            self::Water => 'Water',
            self::Gas => 'Gas',
            self::Power => 'Power / Electricity',
            self::Waste => 'Waste Management',
        };
    }
}
