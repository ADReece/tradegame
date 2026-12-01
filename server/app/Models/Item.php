<?php

namespace App\Models;

use App\Enums\Rarity;
use App\Enums\Slot;
use App\Enums\UseAction;
use Illuminate\Database\Eloquent\Model;

class Item extends Model
{
    protected $guarded = ['id'];

    /** Workshop upgrade level of this copy (0 to 15). Not a column: set by withPlus(). */
    public int $plus = 0;

    /** Pet level of this copy (1 to 20) and pet experience toward the next. Not columns: set by withPet(). */
    public int $petLevel = 1;

    public int $petXp = 0;

    /** This item as a copy upgraded to +$plus. */
    public function withPlus(int $plus): static
    {
        $copy = clone $this;
        $copy->plus = $plus;

        return $copy;
    }

    /** This pet as a copy at pet level $level with $xp pet experience (ignored for anything but pets). */
    public function withPet(int $level, int $xp = 0): static
    {
        $copy = clone $this;
        $copy->petLevel = $this->isPet() ? max(1, $level) : 1;
        $copy->petXp = $this->isPet() ? max(0, $xp) : 0;

        return $copy;
    }

    public function isPet(): bool
    {
        return $this->slot === \App\Enums\Slot::Pet->value;
    }

    /**
     * A pet's stat at its level: its rarity's power for that level, split by
     * the pet's own shape (the item's atk/def/hp columns are only proportions).
     */
    public function petStat(string $stat): int
    {
        $atk = (int) $this->getAttribute('atk');
        $def = (int) $this->getAttribute('def');
        $hp = (int) $this->getAttribute('hp');
        $shape = $atk + $def + $hp / 4;
        if ($shape <= 0) {
            return 0;
        }
        $power = (config('game.pets.power_per_level')[$this->rarity] ?? 1.38) * ($this->petLevel + 2);
        $part = match ($stat) { 'atk' => $atk, 'def' => $def, default => $hp / 4 };

        return (int) round($power * $part / $shape * ($stat === 'hp' ? 4 : 1));
    }

    /** A stat (atk, def, hp) including the upgrade bonus (a share of the base per +, at least 1 per +); pets by their level. */
    public function stat(string $stat): int
    {
        $base = $this->isPet() ? $this->petStat($stat) : (int) $this->{$stat};

        return self::upgraded($base, $this->plus, config('game.workshop.stat_pct'));
    }

    public static function upgraded(int $base, int $plus, int $pct): int
    {
        return $base > 0 && $plus > 0 ? $base + max($plus, (int) round($base * $pct * $plus / 100)) : $base;
    }

    protected function casts(): array
    {
        return ['effects' => 'array'];
    }

    public function slotEnum(): Slot
    {
        return Slot::from($this->slot);
    }

    public function rarityEnum(): Rarity
    {
        return Rarity::from($this->rarity);
    }

    public function useActionEnum(): UseAction
    {
        return UseAction::from($this->use_action);
    }

    /** @return array<string,int> effects that count while worn */
    public function gearEffects(): array
    {
        $known = config('game.effects');

        $fx = array_map('intval', array_intersect_key($this->effects ?? [], $known));

        // Upgrades strengthen bonus effects a little too, up to each effect's cap.
        if ($this->plus > 0) {
            $fx = array_map(fn (int $v) => $v > 0 ? (int) round($v * (1 + config('game.workshop.effect_pct') * $this->plus / 100)) : $v, $fx);
        }
        foreach (config('game.effect_caps') as $k => $cap) {
            if (isset($fx[$k])) {
                $fx[$k] = min($fx[$k], $cap);
            }
        }

        return $fx;
    }

    /** Upgraded (+1 and up) pets and trinkets can be traded; upgraded weapons, shields and armour are bound. */
    public function upgradesTradeable(): bool
    {
        return in_array($this->slotEnum(), [\App\Enums\Slot::Pet, \App\Enums\Slot::Trinket], true);
    }

    /** @return array<string,int> effects applied when consumed */
    public function consumeEffects(): array
    {
        return array_map('intval', array_intersect_key($this->effects ?? [], array_flip(config('game.consume_effects'))));
    }

    /** Human-readable effect lines, e.g. "+5% silver from hunts". */
    public function effectLines(): array
    {
        $lines = [];
        foreach ($this->gearEffects() as $k => $v) {
            if ($v) {
                $lines[] = sprintf(config("game.effects.$k"), $v);
            }
        }
        foreach ($this->consumeEffects() as $k => $v) {
            $lines[] = match ($k) {
                'hp_pct' => "Restores $v% of max HP",
                'hp' => "Restores $v HP",
                'energy' => "Restores $v energy",
                'gold' => "Contains $v gold",
            };
        }

        return $lines;
    }

    public static function byKey(string $key): ?self
    {
        return static::where('key', $key)->first();
    }

    public static function idByKey(string $key): int
    {
        static $cache = [];

        return $cache[$key] ??= (int) static::where('key', $key)->value('id');
    }

    /** Silver the merchant pays for one of these, or null if the merchant won't buy it. */
    public function sellValue(): ?int
    {
        $cfg = config('game.merchant_buys');

        return match ($this->slotEnum()) {
            \App\Enums\Slot::Key => null,
            \App\Enums\Slot::Crate => $cfg['crates'][$this->crateTier() ?? 1] ?? null,
            \App\Enums\Slot::Consumable => $cfg['consumables'][$this->key] ?? $cfg['consumable_default'],
            default => (int) round(($cfg['base'] + $cfg['per_level'] * $this->level_req) * ($cfg['rarity_mult'][$this->rarity] ?? 1)),
        };
    }

    public function crateTier(): ?int
    {
        foreach (config('game.crate_tiers') as $tier => $def) {
            if ($def['key'] === $this->key) {
                return $tier;
            }
        }

        return null;
    }
}
