<?php

namespace App\Services\Game;

use App\Game\GameException;
use App\Game\Mention;
use App\Models\Character;
use App\Models\ChatMessage;
use App\Models\Parcel;
use Illuminate\Support\Facades\DB;

/** Silver and items sent to players in notifications, waiting for them to collect. */
class ParcelService
{
    public function __construct(
        private readonly ChatService $chat,
        private readonly CharacterService $characters,
        private readonly InventoryService $inventory,
    ) {}

    /**
     * Notifies $to and attaches silver and/or an item copy for them to collect.
     * $item: item_id, quantity, and optionally plus, pet_level, pet_xp, suffix.
     *
     * @param  list<Mention>  $links
     * @param  array<string, int|string>|null  $item
     */
    public function send(Character $to, string $text, array $links = [], int $silver = 0, ?array $item = null): ChatMessage
    {
        $parcel = ['character_id' => $to->id, 'silver' => max(0, $silver)];
        if ($item && ($item['quantity'] ?? 0) > 0) {
            $parcel += [
                'item_id' => (int) $item['item_id'], 'quantity' => (int) $item['quantity'], 'plus' => (int) ($item['plus'] ?? 0),
                'pet_level' => (int) ($item['pet_level'] ?? 1), 'pet_xp' => (int) ($item['pet_xp'] ?? 0), 'suffix' => (string) ($item['suffix'] ?? ''),
            ];
        }

        $empty = $parcel['silver'] === 0 && ! isset($parcel['item_id']);

        return $this->chat->notify($to->user, $text, $links, $empty ? null : $parcel);
    }

    /** Collects one parcel into $c's purse and bags. Returns it. */
    public function collect(Character $c, Parcel $parcel): Parcel
    {
        return DB::transaction(function () use ($c, $parcel) {
            $p = Parcel::lockForUpdate()->findOrFail($parcel->id);
            if ($p->character_id !== $c->id) {
                throw new GameException('That is not yours to collect.');
            }
            if ($p->collected_at) {
                throw new GameException('You have already collected that.');
            }
            $this->characters->locked($c, fn (Character $c) => $this->deliver($c, $p));

            return $p;
        });
    }

    /** Collects everything waiting for $c. Returns how many parcels. */
    public function collectAll(Character $c): int
    {
        return DB::transaction(function () use ($c) {
            $parcels = Parcel::where('character_id', $c->id)->waiting()->orderBy('id')->lockForUpdate()->get();
            if ($parcels->isNotEmpty()) {
                $this->characters->locked($c, fn (Character $c) => $parcels->each(fn (Parcel $p) => $this->deliver($c, $p)));
            }

            return $parcels->count();
        });
    }

    private function deliver(Character $c, Parcel $p): void
    {
        if ($p->silver > 0) {
            $c->increment('silver', $p->silver);
        }
        if ($p->item_id && $p->quantity > 0) {
            $this->inventory->give($c, $p->item_id, $p->quantity, plus: (int) $p->plus, petLevel: (int) $p->pet_level, petXp: (int) $p->pet_xp, suffix: (string) $p->suffix);
        }
        $p->update(['collected_at' => now()]);
    }
}
