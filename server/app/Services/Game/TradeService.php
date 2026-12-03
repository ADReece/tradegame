<?php

namespace App\Services\Game;

use App\Game\Mention;
use App\Game\GameException;
use App\Models\Character;
use App\Models\Item;
use App\Models\TradeOffer;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Direct trades between players. The sender's items and silver go into
 * escrow when the offer is made; accepting swaps everything at once under
 * both characters' locks. Bound starter items and keys can't be traded.
 */
class TradeService
{
    public function __construct(
        private readonly CharacterService $characters,
        private readonly InventoryService $inventory,
        private readonly ChatService $chat,
    ) {}

    /**
     * @param  array<int|string,int>  $give  item id (or "id:plus:petLevel:petXp:suffix" for a particular copy) => quantity from the sender
     * @param  array<int|string,int>  $want  the same, from the recipient
     */
    public function offer(Character $from, User $toUser, array $give, int $giveSilver, array $want, int $wantSilver, ?string $note = null): TradeOffer
    {
        $to = $toUser->character ?? throw new GameException('That player has no character.');
        if ($to->id === $from->id) {
            throw new GameException('You cannot trade with yourself.');
        }
        if ($toUser->is_bot) {
            throw new GameException("{$toUser->name} is a bot and doesn't trade.");
        }
        $give = array_filter($give, fn ($q) => $q > 0);
        $want = array_filter($want, fn ($q) => $q > 0);
        if (! $give && ! $want && $giveSilver <= 0 && $wantSilver <= 0) {
            throw new GameException('Add something to give or ask for.');
        }
        if (count($give) > config('game.trades.max_lines') || count($want) > config('game.trades.max_lines')) {
            throw new GameException('Up to '.config('game.trades.max_lines').' different items per side.');
        }
        // Keys are "itemId:plus:petLevel:petXp:suffix" (or just an item id for a plain copy).
        $split = function ($key) {
            $p = explode(':', (string) $key) + [1 => 0, 2 => 1, 3 => 0, 4 => ''];

            return [(int) $p[0], (int) $p[1], (int) $p[2], (int) $p[3], Item::knownSuffix($p[4]) ? $p[4] : ''];
        };
        foreach (array_keys($give + $want) as $key) {
            $item = Item::find($split($key)[0]) ?? throw new GameException('One of those items does not exist.');
            if ($item->slotEnum() === \App\Enums\Slot::Key) {
                throw new GameException('Cache Keys cannot be traded.');
            }
        }
        if (TradeOffer::where('from_id', $from->id)->where('status', 'pending')->count() >= config('game.trades.max_pending_outgoing')) {
            throw new GameException('You have too many offers waiting. Cancel some first.');
        }

        $offer = $this->characters->locked($from, function (Character $c) use ($to, $give, $giveSilver, $want, $wantSilver, $note, $split) {
            if ($c->silver < $giveSilver) {
                throw new GameException('You do not have that much silver.');
            }
            foreach ($give as $key => $qty) {
                [$id, $plus, $lvl, $xp, $suffix] = $split($key);
                $this->inventory->take($c, $id, $qty, tradeable: true, plus: $plus, petLevel: $lvl, petXp: $xp, suffix: $suffix); // into escrow
            }
            $c->silver -= max(0, $giveSilver);
            $c->save();
            $offer = TradeOffer::create([
                'from_id' => $c->id, 'to_id' => $to->id, 'give_silver' => max(0, $giveSilver), 'want_silver' => max(0, $wantSilver),
                'note' => $note !== null && trim($note) !== '' ? mb_substr(ChatService::clean($note), 0, 200) : null,
                'status' => 'pending', 'expires_at' => now()->addHours(config('game.trades.expires_hours')),
            ]);
            foreach (['give' => $give, 'want' => $want] as $side => $lines) {
                foreach ($lines as $key => $qty) {
                    [$id, $plus, $lvl, $xp, $suffix] = $split($key);
                    $offer->lines()->create(['item_id' => $id, 'plus' => $plus, 'pet_level' => $lvl, 'pet_xp' => $xp, 'suffix' => $suffix, 'side' => $side, 'quantity' => $qty]);
                }
            }

            return $offer;
        });

        $who = Mention::player($from);
        $this->chat->notify($toUser, "📦 {$who} sent you a trade offer: {$this->summary($offer->load('lines.item'))}. Open Trades to accept or decline.", [$who, ...$this->itemMentions($offer)]);

        return $offer;
    }

    public function accept(Character $me, TradeOffer $offer): TradeOffer
    {
        $result = DB::transaction(function () use ($me, $offer) {
            $o = TradeOffer::with('lines.item')->lockForUpdate()->findOrFail($offer->id);
            if ($o->to_id !== $me->id) {
                throw new GameException('That offer is not for you.');
            }
            if (! $o->isPending()) {
                throw new GameException('That offer is no longer open.');
            }

            return $this->characters->lockedPair($o->to_id, $o->from_id, function (Character $to, Character $from) use ($o) {
                if ($to->silver < $o->want_silver) {
                    throw new GameException('You do not have the '.number_format($o->want_silver).' silver they asked for.');
                }
                foreach ($o->want() as $line) {
                    $this->inventory->take($to, $line->item_id, $line->quantity, tradeable: true, plus: (int) $line->plus, petLevel: (int) $line->pet_level, petXp: (int) $line->pet_xp, suffix: (string) $line->suffix);
                    $this->inventory->give($from, $line->item_id, $line->quantity, plus: (int) $line->plus, petLevel: (int) $line->pet_level, petXp: (int) $line->pet_xp, suffix: (string) $line->suffix);
                }
                foreach ($o->give() as $line) {
                    $this->inventory->give($to, $line->item_id, $line->quantity, plus: (int) $line->plus, petLevel: (int) $line->pet_level, petXp: (int) $line->pet_xp, suffix: (string) $line->suffix); // out of escrow
                }
                $to->silver = $to->silver - $o->want_silver + $o->give_silver;
                $from->silver += $o->want_silver;
                $to->save();
                $from->save();
                $o->update(['status' => 'accepted', 'resolved_at' => now()]);

                return $o;
            });
        });
        $who = Mention::player($me);
        $this->chat->notify($result->from->user, "✅ {$who} accepted your trade: {$this->summary($result)}.", [$who, ...$this->itemMentions($result)]);

        return $result;
    }

    public function decline(Character $me, TradeOffer $offer): TradeOffer
    {
        return $this->close($offer, 'declined', fn (TradeOffer $o) => $o->to_id === $me->id, 'That offer is not for you.',
            fn (TradeOffer $o) => $this->chat->notify($o->from->user, "❌ {$me->name()} declined your trade. Your side has been returned.", [Mention::player($me)]));
    }

    public function cancel(Character $me, TradeOffer $offer): TradeOffer
    {
        return $this->close($offer, 'cancelled', fn (TradeOffer $o) => $o->from_id === $me->id, 'That is not your offer.',
            fn (TradeOffer $o) => $this->chat->notify($o->to->user, "{$me->name()} withdrew their trade offer.", [Mention::player($me)]));
    }

    /** Expires offers past their time and refunds the escrow. Returns how many. */
    public function expire(): int
    {
        $n = 0;
        foreach (TradeOffer::where('status', 'pending')->where('expires_at', '<=', now())->pluck('id') as $id) {
            $o = $this->close(TradeOffer::find($id), 'expired', fn () => true, '', fn (TradeOffer $o) => $this->chat->notify($o->from->user, "⌛ Your trade offer to {$o->to->name()} expired. Your side has been returned.", [Mention::player($o->to)]), allowExpired: true);
            $n += $o->status === 'expired' ? 1 : 0;
        }

        return $n;
    }

    /** Ends a pending offer and returns the sender's escrowed side. */
    private function close(TradeOffer $offer, string $status, callable $allowed, string $notAllowed, callable $after, bool $allowExpired = false): TradeOffer
    {
        $o = DB::transaction(function () use ($offer, $status, $allowed, $notAllowed, $allowExpired) {
            $o = TradeOffer::with('lines')->lockForUpdate()->findOrFail($offer->id);
            if (! $allowed($o)) {
                throw new GameException($notAllowed);
            }
            if ($o->status !== 'pending' || (! $allowExpired && $o->expires_at->isPast())) {
                throw new GameException('That offer is no longer open.');
            }
            $this->characters->locked($o->from_id, function (Character $from) use ($o) {
                foreach ($o->give() as $line) {
                    $this->inventory->give($from, $line->item_id, $line->quantity, plus: (int) $line->plus, petLevel: (int) $line->pet_level, petXp: (int) $line->pet_xp, suffix: (string) $line->suffix);
                }
                $from->silver += $o->give_silver;
                $from->save();
            });
            $o->update(['status' => $status, 'resolved_at' => now()]);

            return $o;
        });
        $after($o->load('from.user', 'to.user'));

        return $o;
    }

    /** "2× Iron Sword + 50 silver for Lucky Totem" */
    private function lineMention($line): Mention
    {
        return Mention::item($line->item->copyFrom($line));
    }

    /** @return list<Mention> */
    private function itemMentions(TradeOffer $o): array
    {
        return $o->lines->map(fn ($l) => $this->lineMention($l))->all();
    }

    public function summary(TradeOffer $o): string
    {
        $side = function ($lines, int $silver) {
            $parts = $lines->map(fn ($l) => ($l->quantity > 1 ? "{$l->quantity}× " : '').$this->lineMention($l))->all();
            if ($silver > 0) {
                $parts[] = number_format($silver).' silver';
            }

            return $parts ? implode(' + ', $parts) : 'nothing';
        };

        return $side($o->give(), (int) $o->give_silver).' for '.$side($o->want(), (int) $o->want_silver);
    }
}
