<?php

namespace App\Services\Game;

use App\Game\GameException;
use App\Models\Character;
use App\Models\GoldOrder;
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

    /** Everything the shop sells, for clients to render. */
    public function catalogue(): array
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
                $merchant[] = ['item' => $item, 'price' => $price];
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
        $cost = $each * $qty;

        return $this->characters->locked($c, function (Character $c) use ($item, $qty, $cost) {
            if ($c->silver < $cost) {
                throw new GameException('You need '.number_format($cost).' silver for that.');
            }
            $c->silver -= $cost;
            $c->save();
            $this->inventory->give($c, $item->id, $qty);

            return ['item' => $item, 'quantity' => $qty, 'silver_spent' => $cost];
        });
    }

    /** Sell items to the merchant for silver. Bound starter items and keys are refused. */
    public function sellToMerchant(Character $c, Item $item, int $qty): array
    {
        $each = $item->sellValue() ?? throw new GameException('The merchant does not buy that.');
        $qty = max(1, min(999, $qty));

        return $this->characters->locked($c, function (Character $c) use ($item, $qty, $each) {
            $this->inventory->take($c, $item->id, $qty, tradeable: true);
            $c->silver += $each * $qty;
            $c->save();

            return ['item' => $item, 'quantity' => $qty, 'silver_earned' => $each * $qty];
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
