<?php

use App\Http\Controllers\Api\V1;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function () {
    // Public
    Route::get('game', [V1\GameInfoController::class, 'info'])->name('game');
    Route::get('bestiary', [V1\GameInfoController::class, 'bestiary'])->name('bestiary');
    Route::post('webhooks/stripe', V1\StripeWebhookController::class)->name('webhooks.stripe');

    Route::middleware('throttle:auth')->group(function () {
        Route::post('auth/register', [V1\AuthController::class, 'register'])->name('auth.register');
        Route::post('auth/login', [V1\AuthController::class, 'login'])->name('auth.login');
    });

    // The Discord bot itself: which channel each server picked for its posts.
    Route::middleware(['auth:sanctum', 'bot-token', 'throttle:game'])->prefix('discord/guilds')->name('discord.guilds')->group(function () {
        Route::get('/', [V1\DiscordGuildController::class, 'index']);
        Route::put('{guild}', [V1\DiscordGuildController::class, 'update'])->name('.update');
        Route::delete('{guild}', [V1\DiscordGuildController::class, 'destroy'])->name('.destroy');
    });

    // Signed in (session cookie, bearer token, or the Discord bot acting for a linked player)
    Route::middleware(['auth:sanctum', 'act-as-discord', 'character', 'throttle:game'])->group(function () {
        Route::post('auth/logout', [V1\AuthController::class, 'logout'])->name('auth.logout');
        Route::get('me', [V1\AuthController::class, 'me'])->name('me');
        Route::get('tokens', [V1\TokenController::class, 'index'])->name('tokens');
        Route::post('tokens', [V1\TokenController::class, 'store'])->name('tokens.store');
        Route::delete('tokens/{token}', [V1\TokenController::class, 'destroy'])->whereNumber('token')->name('tokens.destroy');

        Route::get('character', [V1\CharacterController::class, 'show'])->name('character');
        Route::post('character/daily', [V1\CharacterController::class, 'daily'])->name('character.daily');
        Route::get('training', [V1\CharacterController::class, 'training'])->name('training');
        Route::post('training', [V1\CharacterController::class, 'train'])->name('training.train');

        Route::get('inventory', [V1\InventoryController::class, 'index'])->name('inventory');
        Route::post('inventory/{item}/use', [V1\InventoryController::class, 'use'])->name('inventory.use');
        Route::post('inventory/salvage', [V1\InventoryController::class, 'salvageMany'])->name('inventory.salvage-many');
        Route::post('inventory/{item}/salvage', [V1\InventoryController::class, 'salvage'])->name('inventory.salvage');
        Route::post('gear/unequip', [V1\InventoryController::class, 'unequip'])->name('gear.unequip');
        Route::middleware('admin')->prefix('admin')->name('admin.')->group(function () {
            Route::get('/', [V1\AdminController::class, 'index'])->name('index');
            Route::post('heal', [V1\AdminController::class, 'heal'])->name('heal');
            Route::post('kill', [V1\AdminController::class, 'kill'])->name('kill');
            Route::post('give', [V1\AdminController::class, 'give'])->name('give');
            Route::post('wipe', [V1\AdminController::class, 'wipe'])->name('wipe');
            Route::get('chat', [V1\AdminChatController::class, 'index'])->name('chat');
            Route::delete('chat/{message}', [V1\AdminChatController::class, 'remove'])->whereNumber('message')->name('chat.remove');
            Route::post('chat/mute', [V1\AdminChatController::class, 'mute'])->name('chat.mute');
            Route::post('chat/unmute', [V1\AdminChatController::class, 'unmute'])->name('chat.unmute');
            Route::get('insights/crates', [V1\AdminInsightController::class, 'crates'])->name('insights.crates');
            Route::get('insights/economy', [V1\AdminInsightController::class, 'economy'])->name('insights.economy');
            Route::get('insights/levelling', [V1\AdminInsightController::class, 'levelling'])->name('insights.levelling');
            Route::get('insights/bots', [V1\AdminInsightController::class, 'bots'])->name('insights.bots');
            Route::get('raids', [V1\AdminInsightController::class, 'raids'])->name('raids');
            Route::post('raids/world', [V1\AdminInsightController::class, 'summonWorld'])->name('raids.world');
            Route::post('raids/event', [V1\AdminInsightController::class, 'startEvent'])->name('raids.event');
            Route::post('raids/{raid}/end', [V1\AdminInsightController::class, 'endRaid'])->whereNumber('raid')->name('raids.end');
            Route::get('balance', [V1\AdminBalanceController::class, 'show'])->name('balance');
            Route::put('balance/draft', [V1\AdminBalanceController::class, 'saveDraft'])->name('balance.draft');
            Route::delete('balance/draft', [V1\AdminBalanceController::class, 'discardDraft'])->name('balance.draft.discard');
            Route::post('balance/publish', [V1\AdminBalanceController::class, 'publish'])->name('balance.publish');
            Route::post('balance/versions/{version}/restore', [V1\AdminBalanceController::class, 'restore'])->whereNumber('version')->name('balance.restore');
            Route::get('balance/content-preview', [V1\AdminBalanceController::class, 'contentPreview'])->name('balance.content-preview');
            Route::post('balance/recalculate', [V1\AdminBalanceController::class, 'recalculate'])->name('balance.recalculate');
            Route::post('simulate', [V1\AdminBalanceController::class, 'simulate'])->name('simulate');
        });
        Route::get('pets', [V1\PetController::class, 'index'])->name('pets');
        Route::post('pets/missions', [V1\PetController::class, 'send'])->name('pets.send');
        Route::post('pets/missions/collect', [V1\PetController::class, 'collect'])->name('pets.collect');
        Route::get('alchemy', [V1\AlchemyController::class, 'index'])->name('alchemy');
        Route::post('alchemy/brew', [V1\AlchemyController::class, 'brew'])->name('alchemy.brew');
        Route::get('expedition', [V1\ExpeditionController::class, 'index'])->name('expedition');
        Route::post('expedition', [V1\ExpeditionController::class, 'start'])->name('expedition.start');
        Route::post('expedition/home', [V1\ExpeditionController::class, 'home'])->name('expedition.home');
        Route::get('workshop', [V1\WorkshopController::class, 'index'])->name('workshop');
        Route::post('workshop/upgrade', [V1\WorkshopController::class, 'upgrade'])->name('workshop.upgrade');
        Route::post('workshop/reforge', [V1\WorkshopController::class, 'reforge'])->name('workshop.reforge');

        Route::get('hunt', [V1\HuntController::class, 'show'])->name('hunt.show');
        Route::post('hunt/search', [V1\HuntController::class, 'search'])->name('hunt.search');
        Route::post('hunt/fight', [V1\HuntController::class, 'fight'])->name('hunt.fight');
        Route::post('hunt/flee', [V1\HuntController::class, 'flee'])->name('hunt.flee');
        Route::post('hunt/help', [V1\HuntController::class, 'help'])->name('hunt.help');
        Route::get('encounters', [V1\HuntController::class, 'joinable'])->name('encounters');
        Route::post('encounters/{encounter}/join', [V1\HuntController::class, 'join'])->whereNumber('encounter')->name('encounters.join');

        Route::get('party', [V1\PartyController::class, 'show'])->name('party');
        Route::post('party/invite', [V1\PartyController::class, 'invite'])->name('party.invite');
        Route::post('party/invites/{invite}/accept', [V1\PartyController::class, 'accept'])->whereNumber('invite')->name('party.accept');
        Route::post('party/invites/{invite}/decline', [V1\PartyController::class, 'decline'])->whereNumber('invite')->name('party.decline');
        Route::post('party/leave', [V1\PartyController::class, 'leave'])->name('party.leave');
        Route::post('party/kick', [V1\PartyController::class, 'kick'])->name('party.kick');

        Route::get('guild', [V1\GuildController::class, 'show'])->name('guild');
        Route::post('guild', [V1\GuildController::class, 'create'])->name('guild.create');
        Route::post('guild/invite', [V1\GuildController::class, 'invite'])->name('guild.invite');
        Route::post('guild/invites/{invite}/accept', [V1\GuildController::class, 'accept'])->whereNumber('invite')->name('guild.accept');
        Route::post('guild/invites/{invite}/decline', [V1\GuildController::class, 'decline'])->whereNumber('invite')->name('guild.decline');
        Route::post('guild/leave', [V1\GuildController::class, 'leave'])->name('guild.leave');
        Route::post('guild/kick', [V1\GuildController::class, 'kick'])->name('guild.kick');
        Route::post('guild/rank', [V1\GuildController::class, 'rank'])->name('guild.rank');
        Route::post('guild/settings', [V1\GuildController::class, 'settings'])->name('guild.settings');
        Route::post('guild/bank/deposit', [V1\GuildController::class, 'depositSilver'])->name('guild.bank.deposit');
        Route::post('guild/bank/withdraw', [V1\GuildController::class, 'withdrawSilver'])->name('guild.bank.withdraw');
        Route::post('guild/storage', [V1\GuildController::class, 'deposit'])->name('guild.storage.deposit');
        Route::post('guild/storage/{storage}/withdraw', [V1\GuildController::class, 'withdraw'])->whereNumber('storage')->name('guild.storage.withdraw');
        Route::post('guild/wars', [V1\GuildController::class, 'declareWar'])->name('guild.war');
        Route::post('guild/wars/{war}/surrender', [V1\GuildController::class, 'surrender'])->whereNumber('war')->name('guild.war.surrender');

        Route::get('leaderboard/daily', [V1\LeaderboardController::class, 'daily'])->name('leaderboard.daily');
        Route::get('search', V1\SearchController::class)->name('search');
        Route::get('players', [V1\PlayerController::class, 'rankings'])->name('players');
        Route::get('players/{name}', [V1\PlayerController::class, 'show'])->name('players.show');
        Route::get('players/{name}/preview', [V1\PlayerController::class, 'preview'])->name('players.preview');
        Route::post('players/{name}/attack', [V1\PlayerController::class, 'attack'])->name('players.attack');
        Route::get('attacks', [V1\PlayerController::class, 'attackLog'])->name('attacks');
        Route::get('attacks/incoming', [V1\PlayerController::class, 'incoming'])->name('attacks.incoming');
        Route::post('attacks/{id}/resolve', [V1\PlayerController::class, 'resolve'])->whereNumber('id')->name('attacks.resolve');
        Route::post('attacks/{id}/counter', [V1\PlayerController::class, 'counter'])->whereNumber('id')->name('attacks.counter');

        Route::get('shop', [V1\ShopController::class, 'index'])->name('shop');
        Route::post('shop/gold', [V1\ShopController::class, 'buyGold'])->name('shop.gold');
        Route::post('shop/silver', [V1\ShopController::class, 'buySilver'])->name('shop.silver');
        Route::post('merchant/sell', [V1\ShopController::class, 'sellToMerchant'])->name('merchant.sell');
        Route::post('merchant/sell-many', [V1\ShopController::class, 'sellManyToMerchant'])->name('merchant.sell-many');
        Route::post('shop/checkout', [V1\ShopController::class, 'checkout'])->name('shop.checkout');

        Route::get('crates', [V1\CrateController::class, 'index'])->name('crates');
        Route::post('crates/{item}/open', [V1\CrateController::class, 'open'])->name('crates.open');
        Route::post('forge/{item}', [V1\CrateController::class, 'forge'])->name('forge');

        Route::get('auctions', [V1\AuctionController::class, 'index'])->name('auctions');
        Route::get('auctions/mine', [V1\AuctionController::class, 'mine'])->name('auctions.mine');
        Route::get('auctions/items', [V1\AuctionController::class, 'items'])->name('auctions.items');
        Route::get('auctions/items/{item}', [V1\AuctionController::class, 'itemListings'])->whereNumber('item')->name('auctions.items.show');
        Route::post('auctions', [V1\AuctionController::class, 'store'])->name('auctions.store');
        Route::get('auctions/{auction}', [V1\AuctionController::class, 'show'])->whereNumber('auction')->name('auctions.show');
        Route::post('auctions/{auction}/bid', [V1\AuctionController::class, 'bid'])->whereNumber('auction')->name('auctions.bid');
        Route::post('auctions/{auction}/buyout', [V1\AuctionController::class, 'buyout'])->whereNumber('auction')->name('auctions.buyout');
        Route::delete('auctions/{auction}', [V1\AuctionController::class, 'cancel'])->whereNumber('auction')->name('auctions.cancel');

        Route::get('exchange', [V1\ExchangeController::class, 'index'])->name('exchange');
        Route::get('exchange/candles', [V1\ExchangeController::class, 'candles'])->name('exchange.candles');
        Route::post('exchange/orders', [V1\ExchangeController::class, 'store'])->name('exchange.store');
        Route::delete('exchange/orders/{order}', [V1\ExchangeController::class, 'cancel'])->name('exchange.cancel');

        Route::get('trades', [V1\TradeController::class, 'index'])->name('trades');
        Route::post('trades', [V1\TradeController::class, 'store'])->name('trades.store');
        Route::get('trades/partners', [V1\TradeController::class, 'partners'])->name('trades.partners');
        Route::get('players/{name}/tradeable', [V1\TradeController::class, 'tradeable'])->name('players.tradeable');
        Route::post('trades/{offer}/accept', [V1\TradeController::class, 'accept'])->name('trades.accept');
        Route::post('trades/{offer}/decline', [V1\TradeController::class, 'decline'])->name('trades.decline');
        Route::post('trades/{offer}/cancel', [V1\TradeController::class, 'cancel'])->name('trades.cancel');

        Route::get('raids', [V1\RaidController::class, 'index'])->name('raids');
        Route::post('raids/{raid}/strike', [V1\RaidController::class, 'strike'])->name('raids.strike');

        Route::get('notifications', [V1\NotificationController::class, 'index'])->name('notifications');
        Route::post('notifications/read', [V1\NotificationController::class, 'read'])->name('notifications.read');
        Route::post('notifications/collect', [V1\NotificationController::class, 'collectAll'])->name('notifications.collect');
        Route::post('notifications/parcels/{parcel}/collect', [V1\NotificationController::class, 'collect'])->whereNumber('parcel')->name('notifications.parcels.collect');
        Route::get('chat', [V1\ChatController::class, 'index'])->name('chat');
        Route::post('chat', [V1\ChatController::class, 'store'])->middleware('throttle:chat')->name('chat.send');
    });
});
