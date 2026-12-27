<?php

namespace App\Models;

use App\Enums\Slot;
use App\Game\Combatant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A player's character. Base stats live in columns; gear bonuses are added on
 * read (combatant(), effectiveMaxHp(), effects()).
 *
 * @property int $id
 * @property int $level
 */
class Character extends Model
{
    use HasFactory;

    protected $guarded = ['id', 'user_id'];

    protected function casts(): array
    {
        return [
            'shield_until' => 'datetime',
            'regen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'daily_claimed_on' => 'date',
            'merchant_potions_on' => 'date',
            'party_joined_at' => 'datetime',
            'guild_joined_at' => 'datetime',
            'expedition_until' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function inventory(): HasMany
    {
        return $this->hasMany(InventoryItem::class);
    }

    public function equipped(): HasMany
    {
        return $this->hasMany(EquippedItem::class);
    }

    /** Elixirs drunk (including ones that have worn off; see activeBuffs()). */
    public function buffs(): HasMany
    {
        return $this->hasMany(CharacterBuff::class);
    }

    /** @return \Illuminate\Support\Collection<int, CharacterBuff> elixirs still working */
    public function activeBuffs(): \Illuminate\Support\Collection
    {
        $this->loadMissing('buffs');

        return $this->buffs->filter(fn (CharacterBuff $b) => $b->isActive())->values();
    }

    /** Away on an expedition: can't hunt, raid, attack, counter or train, and can't be attacked. */
    public function onExpedition(): bool
    {
        return $this->expedition_until !== null && $this->expedition_until->isFuture();
    }

    /** Why an action is closed while away, or null when home. */
    public function expeditionBlock(string $what = 'do that'): ?string
    {
        return $this->onExpedition()
            ? "You are away on an expedition until {$this->expedition_until->format('H:i')} UTC and can't $what. Come home early from the Expedition page if you need to."
            : null;
    }

    public function encounter(): BelongsTo
    {
        return $this->belongsTo(Encounter::class);
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    public function guild(): BelongsTo
    {
        return $this->belongsTo(Guild::class);
    }

    public function name(): string
    {
        return $this->user?->name ?? '?';
    }

    /** @return array<int, Item> slot value => item */
    public function gear(): array
    {
        $this->loadMissing('equipped.item');
        $gear = [];
        foreach ($this->equipped as $e) {
            $gear[$e->slot] = $e->item->copyFrom($e);
        }

        return $gear;
    }

    /** @return array<string,int> summed gear effects, plus any elixirs at work */
    public function effects(): array
    {
        $fx = [];
        foreach ($this->gear() as $item) {
            foreach ($item->gearEffects() as $k => $v) {
                $fx[$k] = ($fx[$k] ?? 0) + $v;
            }
        }
        foreach ($this->buffEffects() as $k => $v) {
            $fx[$k] = ($fx[$k] ?? 0) + $v;
        }

        return $fx;
    }

    /** @return array<string,int> what the elixirs at work add, summed */
    public function buffEffects(): array
    {
        $fx = [];
        foreach ($this->activeBuffs() as $b) {
            foreach (array_intersect_key($b->effects ?? [], config('game.effects')) as $k => $v) {
                $fx[$k] = ($fx[$k] ?? 0) + (int) $v;
            }
        }

        return $fx;
    }

    /** $value raised by an elixir's $effect percentage (atk_pct, def_pct, max_hp_pct). */
    private function withBuff(int $value, string $effect): int
    {
        $pct = $this->buffEffects()[$effect] ?? 0;

        return $pct > 0 ? (int) round($value * (1 + $pct / 100)) : $value;
    }

    public function gearBonus(string $stat): int
    {
        return array_sum(array_map(fn (Item $i) => $i->stat($stat), $this->gear()));
    }

    public function effectiveAtk(): int
    {
        return $this->withBuff($this->atk + $this->gearBonus('atk'), 'atk_pct');
    }

    public function effectiveDef(): int
    {
        return $this->withBuff($this->def + $this->gearBonus('def'), 'def_pct');
    }

    public function effectiveMaxHp(): int
    {
        return $this->withBuff($this->max_hp + $this->gearBonus('hp'), 'max_hp_pct');
    }

    public function combatant(): Combatant
    {
        return new Combatant($this->name(), $this->level, $this->effectiveAtk(), $this->effectiveDef(), $this->effectiveMaxHp(), $this->hp, $this->effects());
    }

    /**
     * The party boon: a share (config game.party.boon_pct) of every other
     * party member's attack, defence and max health, gear included.
     *
     * @return array{atk:int, def:int, hp:int}
     */
    public function partyBoon(): array
    {
        if (! $this->party_id) {
            return ['atk' => 0, 'def' => 0, 'hp' => 0];
        }
        $pct = config('game.party.boon_pct') / 100;
        $others = static::with('equipped.item')->where('party_id', $this->party_id)->whereKeyNot($this->id)->get();

        return [
            'atk' => (int) floor($others->sum(fn (self $m) => $m->effectiveAtk()) * $pct),
            'def' => (int) floor($others->sum(fn (self $m) => $m->effectiveDef()) * $pct),
            'hp' => (int) floor($others->sum(fn (self $m) => $m->effectiveMaxHp()) * $pct),
        ];
    }

    /**
     * How you fight creatures and raid bosses: with your party boon. The boon's
     * health sits on top of your own and takes damage first (see afterBoon()).
     *
     * @param  array{atk:int, def:int, hp:int}|null  $boon
     */
    public function huntCombatant(?array $boon = null): Combatant
    {
        $b = $boon ?? $this->partyBoon();

        return new Combatant($this->name(), $this->level, $this->effectiveAtk() + $b['atk'], $this->effectiveDef() + $b['def'], $this->effectiveMaxHp() + $b['hp'], $this->hp > 0 ? $this->hp + $b['hp'] : 0, $this->effects());
    }

    /** Your real health after a fight fought with $boonHp extra: the boon's health is lost first. */
    public static function afterBoon(int $before, int $after, int $boonHp, int $maxHp): int
    {
        $hp = $after <= $before ? $after : max($before, $after - $boonHp);

        return max(0, min($maxHp, $hp));
    }

    public function isShielded(): bool
    {
        return $this->shield_until !== null && $this->shield_until->isFuture();
    }

    public function dailyAvailable(): bool
    {
        return $this->daily_claimed_on === null || $this->daily_claimed_on->lt(now()->utc()->startOfDay());
    }

    public function xpForNextLevel(): int
    {
        return \App\Game\Balance::xpForLevel($this->level);
    }

    public function quantityOf(int $itemId): int
    {
        return (int) $this->inventory()->where('item_id', $itemId)->where('plus', 0)->value('quantity');
    }

    /** Can this character wear $item (stat requirement)? */
    public function meetsRequirement(Item $item): bool
    {
        if ($item->isPet()) {
            return $item->petLevel <= $this->level; // pets have no requirement but can't be above you
        }
        $value = match ($item->slotEnum()->requirement()) {
            'atk' => $this->atk,
            'def' => $this->def,
            default => $this->level,
        };

        return $value >= $item->level_req;
    }

    public function isEquippedSlot(Slot $slot): bool
    {
        return isset($this->gear()[$slot->value]);
    }
}
