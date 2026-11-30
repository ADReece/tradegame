<?php

namespace App\Models;

use App\Enums\Rarity;
use App\Enums\Slot;
use App\Enums\UseAction;
use Illuminate\Database\Eloquent\Model;

class Item extends Model
{
    protected $guarded = ['id'];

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

        return array_map('intval', array_intersect_key($this->effects ?? [], $known));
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
