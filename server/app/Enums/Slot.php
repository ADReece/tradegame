<?php

namespace App\Enums;

enum Slot: int
{
    case Weapon = 1;
    case Shield = 2;
    case Armour = 3;
    case Pet = 4;
    case Consumable = 5;
    case Trinket = 6;
    case Crate = 7;
    case Key = 8;

    public function label(): string
    {
        return $this->name;
    }

    /** Slots a character can wear something in. */
    public static function wearable(): array
    {
        return [self::Weapon, self::Shield, self::Armour, self::Pet, self::Trinket];
    }

    public function isWearable(): bool
    {
        return in_array($this, self::wearable(), true);
    }

    /** Gear that can be salvaged into dust. */
    public function isSalvageable(): bool
    {
        return $this->isWearable();
    }

    /** The stat that gates wearing an item in this slot. */
    public function requirement(): string
    {
        return match ($this) {
            self::Weapon => 'atk',
            self::Shield, self::Armour => 'def',
            default => 'level',
        };
    }
}
