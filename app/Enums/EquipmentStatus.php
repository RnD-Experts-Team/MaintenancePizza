<?php

namespace App\Enums;

/** Where an equipment unit stands (docs/MAINTENANCE.md §8). */
enum EquipmentStatus: string
{
    case Active = 'active';
    case OutOfService = 'out_of_service';
    case InStorage = 'in_storage';
    case Replaced = 'replaced';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::OutOfService => 'Out of service',
            self::InStorage => 'In storage',
            self::Replaced => 'Replaced',
        };
    }
}
