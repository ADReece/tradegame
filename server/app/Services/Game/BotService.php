<?php

namespace App\Services\Game;

use App\Enums\Slot;
use App\Game\GameException;
use App\Models\Character;
use App\Models\Item;
use App\Models\User;
use Illuminate\Support\Str;

/** Wandering bots that hunt and attack players so the world feels alive. */
class BotService
{
    /** Bots never own anything rarer than this (3 = Rare). */
    public const MAX_RARITY = 3;

    private const NAMES = ['Catalonia', 'Estoran', 'Jiovitus', 'Retor', 'RetroBoi', 'IcedUp', 'Forthewin', 'Live2Win', 'PaulStanley', 'Itried', 'DropBass', 'Herewego', 'MagicMan', 'UniverseMan', 'Starfish', 'Grimble', 'Varka', 'Oswin', 'Tamsin', 'Brannoc', 'Ysolde', 'Quill', 'Marrow', 'Sable', 'Thistle'];

    public function __construct(
        private readonly CharacterService $characters,
        private readonly InventoryService $inventory,
        private readonly HuntService $hunts,
        private readonly PvpService $pvp,
    ) {}

    /** @return list<string> names created */
    public function seed(int $count, int $min, int $max): array
    {
        $made = [];
        for ($i = 0; $i < $count; $i++) {
            $name = self::NAMES[array_rand(self::NAMES)].random_int(10, 999);
            if (User::where('name', $name)->exists()) {
                continue;
            }
            $user = User::create(['name' => $name, 'password' => Str::random(40), 'is_bot' => true]);
            $c = $this->characters->createFor($user);
            $level = random_int($min, $max);
            $c->fill([
                'level' => $level,
                'atk' => random_int(max(1, (int) ($level * 0.6)), $level + 1),
                'def' => random_int(max(1, (int) ($level * 0.6)), $level + 1),
                'max_hp' => 100 + 10 * random_int(0, $level),
                'silver' => random_int(50 * $level, 400 * $level),
                'last_seen_at' => now(),
            ])->save();
            $this->characters->locked($c, function (Character $c) {
                $this->equipRandomGear($c);
                $c->hp = $c->effectiveMaxHp();
                $c->save();
            });
            $made[] = "$name (level $level)";
        }

        return $made;
    }

    /**
     * Dresses a bot in random gear it can wear, never above Rare: always a
     * weapon, shield and armour; usually a pet and a trinket or two. Each
     * piece is a random rarity (mostly Common) from roughly the bot's tier.
     */
    public function equipRandomGear(Character $c): void
    {
        $slots = [[Slot::Weapon, 100, null], [Slot::Shield, 100, null], [Slot::Armour, 100, null], [Slot::Pet, 70, null], [Slot::Trinket, 60, 'trinket'], [Slot::Trinket, 40, 'trinket2']];
        foreach ($slots as [$slot, $chance, $position]) {
            if (random_int(1, 100) > $chance) {
                continue;
            }
            $roll = random_int(1, 100);
            $rarity = min(self::MAX_RARITY, $roll <= 45 ? 1 : ($roll <= 80 ? 2 : 3));
            $cap = match ($slot->requirement()) {
                'atk' => $c->atk,
                'def' => $c->def,
                default => $c->level,
            };
            $pick = fn (int $r, int $floor) => Item::where('slot', $slot->value)->whereIn('source', ['drop', 'crate'])->where('rarity', $r)
                ->whereBetween('level_req', [$floor, $cap])->inRandomOrder()->first();
            $item = null;
            // Something from about their tier first, then anything they can wear, stepping down in rarity.
            for ($r = $rarity; $r >= 1 && ! $item; $r--) {
                $item = $pick($r, max(0, $cap - 15)) ?? $pick($r, 0);
            }
            if (! $item) {
                continue;
            }
            $this->inventory->give($c, $item->id);
            try {
                $this->inventory->equip($c, $item, 0, $position);
            } catch (GameException) {
                $this->inventory->take($c, $item->id);
            }
        }
    }

    /** Ten random bots hunt three times and attack someone near their level. */
    public function act(): int
    {
        $bots = Character::whereHas('user', fn ($q) => $q->where('is_bot', true))->inRandomOrder()->limit(10)->get();
        foreach ($bots as $bot) {
            for ($i = 0; $i < 3; $i++) {
                try {
                    $this->hunts->hunt($bot);
                } catch (GameException) {
                    break;
                }
            }
            $target = Character::where('id', '<>', $bot->id)->whereBetween('level', [$bot->level, $bot->level + 5])
                ->where(fn ($q) => $q->whereNull('shield_until')->orWhere('shield_until', '<', now()))->inRandomOrder()->first();
            if ($target) {
                try {
                    $this->pvp->attack($bot->fresh(), $target);
                } catch (GameException) {
                }
            }
        }

        return $bots->count();
    }
}
