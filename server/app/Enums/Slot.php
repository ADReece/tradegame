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
    /** Herbs and other alchemy reagents: brewed into elixirs at the Alchemy bench. */
    case Reagent = 10;

    public function label(): string
    {
        return $this->name;
    }

    /** The equipped-items slot for a second trinket (items themselves are always Trinket). */
    public const TRINKET_2 = 9;

    /**
     * Where gear is worn: name => equipped slot. Two trinkets can be worn.
     *
     * @return array<string,int>
     */
    public static function gearPositions(): array
    {
        return ['weapon' => 1, 'shield' => 2, 'armour' => 3, 'pet' => 4, 'trinket' => 6, 'trinket2' => self::TRINKET_2];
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
