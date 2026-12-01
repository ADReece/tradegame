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
            'party_joined_at' => 'datetime',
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

    public function encounter(): BelongsTo
    {
        return $this->belongsTo(Encounter::class);
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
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
            $gear[$e->slot] = $e->item->withPlus((int) $e->plus);
        }

        return $gear;
    }

    /** @return array<string,int> summed gear effects */
    public function effects(): array
    {
        $fx = [];
        foreach ($this->gear() as $item) {
            foreach ($item->gearEffects() as $k => $v) {
                $fx[$k] = ($fx[$k] ?? 0) + $v;
            }
        }

        return $fx;
    }

    public function gearBonus(string $stat): int
    {
        return array_sum(array_map(fn (Item $i) => $i->stat($stat), $this->gear()));
    }

    public function effectiveAtk(): int
    {
        return $this->atk + $this->gearBonus('atk');
    }

    public function effectiveDef(): int
    {
        return $this->def + $this->gearBonus('def');
    }

    public function effectiveMaxHp(): int
    {
        return $this->max_hp + $this->gearBonus('hp');
    }

    public function combatant(): Combatant
    {
        return new Combatant($this->name(), $this->level, $this->effectiveAtk(), $this->effectiveDef(), $this->effectiveMaxHp(), $this->hp, $this->effects());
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
