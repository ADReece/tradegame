<?php

namespace App\Services\Game;

use App\Game\GameException;
use App\Models\Character;
use App\Models\GoldOrder;
use App\Models\InventoryItem;
use App\Models\Item;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class ShopService
{
    public function __construct(
        private readonly CharacterService $characters,
        private readonly InventoryService $inventory,
    ) {}

    /** Health potions $c has bought from the merchant today (UTC). */
    public static function potionsToday(Character $c): int
    {
        return $c->merchant_potions_on !== null && $c->merchant_potions_on->gte(now()->utc()->startOfDay()) ? (int) $c->merchant_potions_today : 0;
    }

    /** The price multiplier for the $nth daily-limited potion bought today (1 = the first). */
    public static function dailyMultiplier(int $nth): int
    {
        $mult = 1;
        foreach (config('game.merchant_daily.tiers') as $after => $m) {
            if ($nth > $after) {
                $mult = $m;
            }
        }

        return $mult;
    }

    /** Silver for $qty of an item costing $each, when $already have been bought today. */
    public static function dailyCost(int $each, int $already, int $qty): int
    {
        $cost = 0;
        for ($i = 1; $i <= $qty; $i++) {
            $cost += $each * self::dailyMultiplier($already + $i);
        }

        return $cost;
    }

    public static function isDailyLimited(string $key): bool
    {
        return in_array($key, config('game.merchant_daily.items'), true);
    }

    /** The daily potion count and price tiers, for clients. */
    public function dailyInfo(Character $c): array
    {
        $tiers = [];
        $thresholds = array_keys(config('game.merchant_daily.tiers'));
        foreach (config('game.merchant_daily.tiers') as $after => $mult) {
            $next = current(array_filter($thresholds, fn ($t) => $t > $after)) ?: null;
            $tiers[] = ['from' => $after + 1, 'to' => $next, 'multiplier' => $mult];
        }

        return [
            'items' => config('game.merchant_daily.items'),
            'bought_today' => self::potionsToday($c),
            'tiers' => $tiers,
            'resets_at' => now()->utc()->addDay()->startOfDay()->toIso8601String(),
        ];
    }

    /** Everything the shop sells, for clients to render. Merchant prices are $c's next price today. */
    public function catalogue(?Character $c = null): array
    {
        $gold = [];
        foreach (config('game.gold_prices') as $key => $bundles) {
            if (! $item = Item::byKey($key)) {
                continue;
            }
            foreach ($bundles as $qty => $price) {
                $gold[] = ['item' => $item, 'quantity' => $qty, 'price' => $price, 'saving_pct' => $qty > 1 ? (int) round(100 - $price / ($bundles[1] * $qty) * 100) : 0];
            }
        }
        $merchant = [];
        foreach (config('game.merchant') as $key => $price) {
            if ($item = Item::byKey($key)) {
                $limited = self::isDailyLimited($key);
                $now = $limited && $c ? $price * self::dailyMultiplier(self::potionsToday($c) + 1) : $price;
                $merchant[] = ['item' => $item, 'price' => $now, 'base_price' => $price, 'daily_limited' => $limited];
            }
        }
        $packages = [];
        foreach (config('game.gold_packages') as $key => $p) {
            $packages[] = ['key' => $key] + $p + ['currency' => config('game.stripe.currency')];
        }

        return ['gold' => $gold, 'merchant' => $merchant, 'packages' => $packages, 'payments_enabled' => $this->paymentsEnabled()];
    }

    public function buyWithGold(Character $c, string $key, int $qty): array
    {
        $price = config("game.gold_prices.$key.$qty") ?? throw new GameException('That bundle does not exist.');
        $item = Item::byKey($key) ?? throw new GameException('That item is missing.');

        return $this->characters->locked($c, function (Character $c) use ($item, $qty, $price) {
            if ($c->gold < $price) {
                throw new GameException('You need '.number_format($price).' gold for that.');
            }
            $c->gold -= $price;
            $c->save();
            $this->inventory->give($c, $item->id, $qty);

            return ['item' => $item, 'quantity' => $qty, 'gold_spent' => $price];
        });
    }

    public function buyWithSilver(Character $c, string $key, int $qty): array
    {
        $each = config("game.merchant.$key") ?? throw new GameException('The merchant does not sell that.');
        $qty = max(1, min(config('game.merchant_max_qty'), $qty));
        $item = Item::byKey($key) ?? throw new GameException('That item is missing.');
        $limited = self::isDailyLimited($key);

        return $this->characters->locked($c, function (Character $c) use ($item, $qty, $each, $limited) {
            $already = $limited ? self::potionsToday($c) : 0;
            $cost = $limited ? self::dailyCost($each, $already, $qty) : $each * $qty;
            if ($c->silver < $cost) {
                $extra = $limited && $cost > $each * $qty ? ' Health potions cost more once you have bought '.array_keys(config('game.merchant_daily.tiers'))[1].' today.' : '';
                throw new GameException('You need '.number_format($cost).' silver for that.'.$extra);
            }
            $c->silver -= $cost;
            if ($limited) {
                $c->merchant_potions_today = $already + $qty;
                $c->merchant_potions_on = now()->utc()->toDateString();
            }
            $c->save();
            $this->inventory->give($c, $item->id, $qty);

            return ['item' => $item, 'quantity' => $qty, 'silver_spent' => $cost];
        });
    }

    /**
     * Sell items to the merchant for silver. Bound starter items and keys are
     * refused. Name the copy (+ level, pet level and experience, suffix);
     * without one the merchant takes your least valuable sellable copy, plain
     * before reforged. A suffix doesn't change what the merchant pays.
     */
    public function sellToMerchant(Character $c, Item $item, int $qty, ?int $plus = null, ?int $petLevel = null, ?int $petXp = null, ?string $suffix = null): array
    {
        $each = $item->sellValue() ?? throw new GameException('The merchant does not buy that.');
        $qty = max(1, min(999, $qty));

        return $this->characters->locked($c, function (Character $c) use ($item, $qty, $each, $plus, $petLevel, $petXp, $suffix) {
            if ($petLevel === null && $petXp === null) {
                $copy = InventoryItem::where('character_id', $c->id)->where('item_id', $item->id)
                    ->when($plus !== null, fn ($q) => $q->where('plus', $plus))
                    ->when($suffix !== null, fn ($q) => $q->where('suffix', $suffix))
                    ->whereRaw('quantity - bound_quantity >= ?', [$qty])
                    ->orderBy('plus')->orderByRaw("CASE WHEN suffix = '' THEN 0 ELSE 1 END")->orderBy('pet_level')->orderBy('pet_xp')->first();
                [$plus, $petLevel, $petXp, $suffix] = $copy ? [(int) $copy->plus, (int) $copy->pet_level, (int) $copy->pet_xp, (string) $copy->suffix] : [$plus ?? 0, 1, 0, $suffix ?? ''];
            }
            $this->inventory->take($c, $item->id, $qty, tradeable: true, plus: $plus ?? 0, petLevel: $petLevel ?? 1, petXp: $petXp ?? 0, suffix: $suffix ?? '');
            $c->silver += $each * $qty;
            $c->save();

            return ['item' => $item, 'quantity' => $qty, 'silver_earned' => $each * $qty];
        });
    }

    /**
     * Sell a list of copies (item_id, quantity, and optionally plus, pet_level,
     * pet_xp, suffix) in one go. If any of them can't be sold, nothing is.
     *
     * @return array{quantity: int, silver_earned: int}
     */
    public function sellManyToMerchant(Character $c, array $copies): array
    {
        return $this->characters->locked($c, function (Character $c) use ($copies) {
            $items = Item::findMany(array_column($copies, 'item_id'))->keyBy('id');
            $opt = fn (array $r, string $k) => isset($r[$k]) ? (int) $r[$k] : null;
            $sold = ['quantity' => 0, 'silver_earned' => 0];
            foreach ($copies as $r) {
                $item = $items[$r['item_id']] ?? throw new GameException('Unknown item.');
                try {
                    $s = $this->sellToMerchant($c, $item, (int) ($r['quantity'] ?? 1), $opt($r, 'plus'), $opt($r, 'pet_level'), $opt($r, 'pet_xp'), array_key_exists('suffix', $r) ? (string) $r['suffix'] : null);
                } catch (GameException $e) {
                    throw new GameException("{$item->name}: {$e->getMessage()}");
                }
                $sold['quantity'] += $s['quantity'];
                $sold['silver_earned'] += $s['silver_earned'];
            }

            return $sold;
        });
    }

    // ---------------------------------------------------------------------
    // Real-money gold via Stripe Checkout
    // ---------------------------------------------------------------------

    public function paymentsEnabled(): bool
    {
        return (bool) config('game.stripe.secret_key') && (bool) config('game.stripe.webhook_secret');
    }

    /** Creates a pending order and a Checkout session. Returns the URL to send the player to. */
    public function checkout(User $user, string $package): string
    {
        if (! $this->paymentsEnabled()) {
            throw new GameException('Card payments are not set up on this server yet.');
        }
        $pkg = config("game.gold_packages.$package") ?? throw new GameException('Unknown package.');
        $currency = config('game.stripe.currency');
        $order = GoldOrder::create(['user_id' => $user->id, 'package' => $package, 'gold' => $pkg['gold'], 'amount' => $pkg['price'], 'currency' => $currency]);
        $client = rtrim(config('game.client_url'), '/');
        $res = Http::asForm()->withBasicAuth(config('game.stripe.secret_key'), '')->timeout(20)
            ->post('https://api.stripe.com/v1/checkout/sessions', [
                'mode' => 'payment',
                'success_url' => $client.'/shop?paid=1',
                'cancel_url' => $client.'/shop?cancelled=1',
                'client_reference_id' => (string) $order->id,
                'metadata[order_id]' => (string) $order->id,
                'line_items[0][quantity]' => 1,
                'line_items[0][price_data][currency]' => $currency,
                'line_items[0][price_data][unit_amount]' => $pkg['price'],
                'line_items[0][price_data][product_data][name]' => $pkg['label'].' ('.number_format($pkg['gold']).' gold)',
            ]);
        if ($res->failed()) {
            throw new GameException('Could not start the payment. Please try again later.');
        }
        $order->update(['provider_ref' => $res->json('id')]);

        return $res->json('url');
    }

    public static function verifyStripeSignature(string $payload, string $header, string $secret, int $tolerance = 300): bool
    {
        $ts = null;
        $sigs = [];
        foreach (explode(',', $header) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($k === 't') {
                $ts = (int) $v;
            } elseif ($k === 'v1') {
                $sigs[] = $v;
            }
        }
        if (! $ts || ! $sigs || abs(time() - $ts) > $tolerance) {
            return false;
        }
        $expected = hash_hmac('sha256', $ts.'.'.$payload, $secret);
        foreach ($sigs as $s) {
            if (hash_equals($expected, $s)) {
                return true;
            }
        }

        return false;
    }

    /** Credits an order exactly once. */
    public function fulfil(int $orderId, string $providerRef): bool
    {
        return DB::transaction(function () use ($orderId, $providerRef) {
            $order = GoldOrder::lockForUpdate()->find($orderId);
            if (! $order || $order->status !== 'pending') {
                return false;
            }
            $order->update(['status' => 'paid', 'paid_at' => now(), 'provider_ref' => $providerRef]);
            $character = Character::where('user_id', $order->user_id)->lockForUpdate()->first();
            if ($character) {
                $character->increment('gold', $order->gold);
            }

            return true;
        });
    }
}
