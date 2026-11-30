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
                foreach ([Slot::Weapon, Slot::Shield, Slot::Armour] as $slot) {
                    $item = Item::where('slot', $slot->value)->where('source', 'drop')->where('rarity', '<=', 3)
                        ->where('level_req', '<=', min($c->atk, $c->def))->orderByDesc('level_req')->inRandomOrder()->first();
                    if ($item) {
                        $this->inventory->give($c, $item->id);
                        $this->inventory->equip($c, $item);
                    }
                }
                $c->hp = $c->effectiveMaxHp();
                $c->save();
            });
            $made[] = "$name (level $level)";
        }

        return $made;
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
            $target = Character::where('id', '<>', $bot->id)->whereBetween('level', [$bot->level - config('game.pvp.level_range'), $bot->level + config('game.pvp.level_range')])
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
