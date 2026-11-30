<?php

namespace App\Enums;

enum Rarity: int
{
    case Consumable = 0;
    case Common = 1;
    case Uncommon = 2;
    case Rare = 3;
    case Epic = 4;
    case Legendary = 5;
    case Mythic = 6;

    public function label(): string
    {
        return $this->name;
    }

    public function key(): string
    {
        return strtolower($this->name);
    }
}
