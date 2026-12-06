# tradeGame Discord bot

Play tradeGame from a Discord server. Every slash command calls the tradeGame
API as the player's linked character, so the bot holds no game state and
every game rule is enforced by the server.

## How linking works

Players link once by choosing **Log in with Discord** on the website (or
**Settings → Link Discord** for an existing character). Until then, any
command replies privately with a button to do that. Running `/link` shows the
same button, or confirms who you are playing as.

## Commands

| Command | What it does |
|---|---|
| `/profile` | Health, energy, XP, stats, wallet, gear and bonuses |
| `/hunt` | Search the wilds: see the creature and your odds, then **Fight** or **Flee** (2 energy) |
| `/daily` | Claim the daily gold and silver |
| `/inventory [filter]` | Your bags (🔒 marks bound starter items) |
| `/use item` | Equip gear or drink a potion (autocomplete) |
| `/unequip slot`, `/salvage item [quantity]` | Manage gear, turn it into dust |
| `/train stat` | Train with the Sensei |
| `/shop`, `/buy item [quantity]` | Gold shop (keys, energy potions) and merchant (health potions). Crates aren't sold. |
| `/open crate [quantity]` | Open up to 50 crates at once (one Cache Key each); best prize first, then everything you got |
| `/ranks`, `/attack player` | Blood Ranks; attack results are posted publicly |
| `/raid` | World boss and live raid events, with **Strike** buttons |
| `/auctions [search] [sort]`, `/buyout id [quantity]`, `/bid id amount`, `/collect` | Auction house; purchases and sale silver arrive in notifications to `/collect` |
| `/inspect player` | A player's profile: stats, gear, Blood rank and PvP record |
| `/chat message`, `/whisper player message` | World chat and whispers |
| `/sell item [quantity]` | Sell items to the merchant for silver |
| `/trade player [give] [give_quantity] [give_silver] [want] [want_quantity] [want_silver] [note]` | Offer another player a direct trade (held in escrow for 24 hours) |
| `/trades` | Offers waiting for you (Accept / Decline) and ones you sent (Withdraw) |
| `/exchange` | The gold exchange: last price, the order book and your orders (Cancel buttons) |
| `/gold side quantity price` | Buy or sell gold for silver on the exchange |

Everything except PvP results is private to the person who ran the command.

## Setup

1. **Discord application:** create one at <https://discord.com/developers/applications>.
   - **Bot:** create a bot and copy its token (`DISCORD_TOKEN`). No privileged intents are needed.
   - **OAuth2 → General:** copy the client id (`DISCORD_APP_ID`) and client secret. Add the redirect `https://<your game>/auth/discord/callback`.
   - **Website login:** put the client id and secret in the **server** `.env` as `DISCORD_CLIENT_ID` / `DISCORD_CLIENT_SECRET`.
   - **Invite the bot:** OAuth2 → URL generator, scopes `bot` and `applications.commands`, permission *Send Messages*.
2. **API token for the bot:** on the game server run
   ```bash
   php artisan game:discord-bot-token
   ```
   and put the printed token in `TRADEGAME_API_TOKEN`. It can only act for linked players. To rotate it, run the command again with `--revoke`.
3. **Configure and run:**
   ```bash
   cp .env.example .env    # fill it in
   npm ci && npm run build
   npm run register        # once, and whenever commands change
   npm start
   ```
   Or use Docker: `docker build -t tradegame-bot . && docker run --env-file .env tradegame-bot`.
4. **Optional chat relay:** set `DISCORD_RELAY_CHANNEL_ID` and the Reverb settings to mirror world chat and raid announcements into a channel. Whispers are never relayed.

## Tests

```bash
npm test   # unit tests
TG_API=http://127.0.0.1:8000 TG_BOT_TOKEN=... TG_LINKED_DISCORD_ID=... npm test   # plus live API tests
```
