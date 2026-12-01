<?php

namespace App\Services\Game;

use App\Enums\Slot;
use App\Events\PlayerNotice;
use App\Game\GameException;
use App\Models\AdminAction;
use App\Models\Character;
use App\Models\Item;
use App\Models\User;

/**
 * Admin tools: heal or kill a player, and give them silver, gold, keys,
 * crates, potions or any other item. Every action is recorded in
 * admin_actions, and the player gets a private notice saying what happened.
 */
class AdminService
{
    /** Most that can be given in one go, so a typo can't wreck the economy. */
    public const LIMITS = ['silver' => 10_000_000, 'gold' => 100_000, 'item' => 1000];

    public function __construct(
        private readonly CharacterService $characters,
        private readonly InventoryService $inventory,
        private readonly ChatService $chat,
    ) {}

    /** Things that can be given, for pickers: currencies, then keys, crates and potions. */
    public function giftables(): array
    {
        $items = Item::whereIn('slot', [Slot::Key->value, Slot::Crate->value, Slot::Consumable->value])->whereNotNull('key')
            ->orderByDesc('slot')->orderBy('rarity')->get(['key', 'name', 'slot', 'rarity']);

        return array_merge(
            [['key' => 'silver', 'name' => 'Silver', 'kind' => 'currency'], ['key' => 'gold', 'name' => 'Gold', 'kind' => 'currency']],
            $items->map(fn (Item $i) => ['key' => $i->key, 'name' => $i->name, 'kind' => match ($i->slotEnum()) { Slot::Key => 'key', Slot::Crate => 'crate', default => 'potion' }])->all(),
        );
    }

    public function target(string $name): User
    {
        $user = User::where('name', $name)->first();
        if (! $user?->character) {
            throw new GameException("There is nobody called “{$name}”.");
        }

        return $user;
    }

    /** Full health and energy. */
    public function heal(?User $admin, string $name): Character
    {
        $user = $this->target($name);
        $c = $this->characters->locked($user->character, function (Character $c) {
            $this->characters->regen($c);
            $c->hp = $c->effectiveMaxHp();
            $c->energy = max($c->energy, $c->max_energy);
            $c->save();

            return $c;
        });
        $this->record($admin, $user, 'heal', ['hp' => $c->hp, 'energy' => $c->energy]);
        $this->tell($user, 'An admin restored your health and energy.');

        return $c;
    }

    /** Health to zero: they can't fight until they regenerate or drink a potion. */
    public function kill(?User $admin, string $name): Character
    {
        $user = $this->target($name);
        $c = $this->characters->locked($user->character, function (Character $c) {
            $this->characters->regen($c);
            $c->hp = 0;
            $c->save();

            return $c;
        });
        $this->record($admin, $user, 'kill');
        $this->tell($user, 'You were struck down by an admin.');

        return $c;
    }

    /**
     * Gives silver, gold, or $amount of an item (by key, e.g. "key_cache" or
     * "crate_void"). Gifted items are bound, so they can't be sold on.
     *
     * @return array{what:string, amount:int, character:Character}
     */
    public function give(?User $admin, string $name, string $what, int $amount): array
    {
        $user = $this->target($name);
        $currency = in_array($what, ['silver', 'gold'], true);
        $item = $currency ? null : (Item::byKey($what) ?? throw new GameException("There is no item “{$what}”."));
        $limit = self::LIMITS[$currency ? $what : 'item'];
        if ($amount < 1 || $amount > $limit) {
            throw new GameException('Give between 1 and '.number_format($limit).' at a time.');
        }
        $label = $currency ? $what : $item->name;

        $c = $this->characters->locked($user->character, function (Character $c) use ($currency, $what, $item, $amount) {
            if ($currency) {
                $c->{$what} += $amount;
                $c->save();
            } else {
                $this->inventory->give($c, $item->id, $amount, bound: true);
            }

            return $c;
        });
        $this->record($admin, $user, 'give', ['what' => $what, 'amount' => $amount]);
        $this->tell($user, 'An admin gave you '.number_format($amount).' × '.$label.'.');

        return ['what' => $label, 'amount' => $amount, 'character' => $c->fresh()];
    }

    /** Recent admin actions, newest first. */
    public function log(int $limit = 30): array
    {
        return AdminAction::with('admin:id,name', 'target:id,name')->latest('id')->limit($limit)->get()->map(fn (AdminAction $a) => [
            'id' => $a->id,
            'admin' => $a->admin?->name ?? 'console',
            'target' => $a->target?->name,
            'action' => $a->action,
            'details' => $a->details,
            'at' => $a->created_at->toIso8601String(),
        ])->all();
    }

    private function record(?User $admin, User $target, string $action, ?array $details = null): void
    {
        AdminAction::create(['admin_id' => $admin?->id, 'target_id' => $target->id, 'action' => $action, 'details' => $details]);
    }

    private function tell(User $user, string $text): void
    {
        if ($user->is_bot) {
            return;
        }
        // The action has already happened; a live-update hiccup must not make it look like it failed.
        try {
            $this->chat->notify($user, $text);
            event(new PlayerNotice($user, 'admin', ['text' => $text]));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
