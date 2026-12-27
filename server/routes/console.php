<?php

use App\Models\Character;
use App\Models\Raid;
use App\Services\Game\AlchemyService;
use App\Services\Game\AuctionService;
use App\Services\Game\BotService;
use App\Services\Game\CharacterService;
use App\Services\Game\ChatService;
use App\Services\Game\GuildService;
use App\Services\Game\InsightService;
use App\Services\Game\MarketService;
use App\Services\Game\PvpService;
use App\Services\Game\RaidService;
use App\Services\Game\TradeService;
use Illuminate\Support\Facades\Schedule;

// Every minute: regeneration for everyone, auctions, raid events.
Schedule::call(function (CharacterService $characters) {
    Character::where('regen_at', '<', now()->subMinute())->pluck('id')
        ->each(fn ($id) => $characters->locked($id, fn ($c) => $characters->regen($c)));
})->everyMinute()->name('game:regen')->withoutOverlapping();

Schedule::call(fn (AuctionService $auctions) => $auctions->settle())->everyMinute()->name('game:auctions')->withoutOverlapping();
// Raid events, and the world boss respawning an hour after it falls.
Schedule::call(fn (RaidService $raids) => $raids->tick())->everyMinute()->name('game:raid-events')->withoutOverlapping();
// Attacks whose counter window closed with nobody asking for the result.
Schedule::call(fn (PvpService $pvp) => $pvp->resolveDue())->everyFiveSeconds()->name('game:pvp')->withoutOverlapping();
Schedule::call(fn (GuildService $guilds) => $guilds->endDueWars())->everyMinute()->name('game:guild-wars')->withoutOverlapping();
Schedule::call(fn (TradeService $trades) => $trades->expire())->everyMinute()->name('game:trades')->withoutOverlapping();
// Bots trade gold on the exchange so its price moves.
Schedule::call(fn (MarketService $market) => $market->tick())->everyMinute()->name('game:market')->withoutOverlapping();

// Hourly: bots act, old chat is pruned.
Schedule::call(fn (BotService $bots) => $bots->act())->everyTwoMinutes()->name('game:bots')->withoutOverlapping();
Schedule::call(fn (ChatService $chat) => $chat->prune())->hourly()->name('game:chat-prune');
// New bots at low levels wherever real players are, as the old ones level up and move on.
Schedule::call(fn (BotService $bots) => $bots->topUp())->hourly()->name('game:bot-topup')->withoutOverlapping();

// Admin insights: an hourly economy snapshot; bot turn logs and old snapshots pruned daily.
Schedule::call(fn (InsightService $insights) => $insights->snapshot())->hourly()->name('game:economy-snapshot');
Schedule::call(fn (InsightService $insights) => $insights->prune())->daily()->name('game:insights-prune');
// Elixirs that wore off over a day ago.
Schedule::call(fn (AlchemyService $alchemy) => $alchemy->prune())->hourly()->name('game:buffs-prune');
