#!/usr/bin/env node
// tradeGame levelling bot: hunts through the public API, trains attack and
// defence with its silver, heals up (potions or resting), wears upgrades and
// sells gear it doesn't need. Health Potions are only bought at the normal
// price (the merchant charges far more past 20 a day); after that it rests.
// Energy Potions in your bags are drunk when you're too tired to hunt.
// No dependencies; Node 18+.
//
//   TG_URL=https://tradegame.example.com TG_NAME=me TG_PASSWORD=... node tools/level-bot.mjs
//   TG_TOKEN=1|abc... node tools/level-bot.mjs --keep 4 --min-win 70
//
// Sign in with TG_TOKEN (an API token: make one in Settings > API tokens on the
// site; this is the way in for accounts that log in with Discord) or
// TG_NAME + TG_PASSWORD (it makes a token for this run). Every option can be a flag or an environment variable:
//
//   --keep N         KEEP_RARITY    Never sell gear of this rarity or rarer (default 4 = Epic).
//                                   1 Common, 2 Uncommon, 3 Rare, 4 Epic, 5 Legendary, 6 Mythic.
//   --min-win PCT    MIN_WIN        Fight only when the odds of winning are at least this (default 60).
//                                   Weaker finds are fled from (2 energy).
//   --heal-below PCT HEAL_BELOW     Drink potions when health drops below this % (default 70).
//   --stock N        POTION_STOCK   How many Health Potions to buy when you run out (default 3),
//                                   never past the daily normal-price limit.
//                                   Silver goes on training attack and defence first; potions are
//                                   only bought once you have none left.
//   --rest           REST=1         Heal by resting (free, 10% a minute) instead of drinking potions.
//   --no-train       TRAIN=0        Don't spend silver training attack and defence.
//   --max-hunts N    MAX_HUNTS      Stop after this many fights (default: run until stopped).
//   --dry-run        DRY_RUN=1      Show what it would equip and sell without doing either.
//
// Stop it any time with Ctrl+C.

const args = process.argv.slice(2)
const flag = (name, env, fallback) => {
  const i = args.indexOf(`--${name}`)
  if (i >= 0) return args[i + 1] && !args[i + 1].startsWith('--') ? args[i + 1] : 'true'
  return process.env[env] ?? fallback
}
const BASE = (process.env.TG_URL ?? 'http://localhost:8000').replace(/\/$/, '') + '/api/v1'
const KEEP_RARITY = Number(flag('keep', 'KEEP_RARITY', 4))
const MIN_WIN = Number(flag('min-win', 'MIN_WIN', 60))
const HEAL_BELOW = Number(flag('heal-below', 'HEAL_BELOW', 70))
const POTION_STOCK = Number(flag('stock', 'POTION_STOCK', 3))
const REST = ['1', 'true'].includes(String(flag('rest', 'REST', '')))
const TRAIN = !args.includes('--no-train') && !['0', 'false'].includes(String(process.env.TRAIN ?? ''))
const MAX_HUNTS = Number(flag('max-hunts', 'MAX_HUNTS', Infinity))
const DRY_RUN = ['1', 'true'].includes(String(flag('dry-run', 'DRY_RUN', '')))
const RARITY = ['Consumable', 'Common', 'Uncommon', 'Rare', 'Epic', 'Legendary', 'Mythic']
const GEAR_SLOTS = { 1: 'weapon', 2: 'shield', 3: 'armour', 4: 'pet', 6: 'trinket' }

const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
const now = () => new Date().toTimeString().slice(0, 8)
const log = (...m) => console.log(`[${now()}]`, ...m)
const fmt = (v) => Number(v ?? 0).toLocaleString('en-GB')

let token = process.env.TG_TOKEN ?? null
let me = null // latest character, refreshed from every action's response

class GameError extends Error {}

/** One API call. Waits out rate limits; game refusals throw GameError. */
async function api(method, path, body) {
  for (let attempt = 0; ; attempt++) {
    const res = await fetch(BASE + path, {
      method,
      headers: { Accept: 'application/json', ...(body ? { 'Content-Type': 'application/json' } : {}), ...(token ? { Authorization: `Bearer ${token}` } : {}) },
      body: body ? JSON.stringify(body) : undefined,
    }).catch((e) => ({ ok: false, status: 0, error: e }))
    if (res.status === 429 || res.status === 0 || res.status >= 500) {
      const wait = Number(res.headers?.get?.('retry-after') ?? 0) * 1000 || Math.min(60_000, 2000 * 2 ** attempt)
      log(res.status === 429 ? 'Rate limited,' : `Server unreachable (${res.status || res.error?.message}),`, `waiting ${Math.round(wait / 1000)}s`)
      await sleep(wait)
      continue
    }
    const data = await res.json().catch(() => ({}))
    if (res.status === 401) throw new Error('Not signed in: check TG_TOKEN or TG_NAME/TG_PASSWORD.')
    if (!res.ok) throw new GameError(data.message ?? `HTTP ${res.status}`)
    if (data.character) me = data.character
    await sleep(550) // stay well under the 120 requests a minute limit
    return data
  }
}

async function signIn() {
  if (token) return
  const name = process.env.TG_NAME
  const password = process.env.TG_PASSWORD
  if (!name || !password) throw new Error('Set TG_TOKEN, or TG_NAME and TG_PASSWORD.')
  token = (await api('POST', '/auth/login', { name, password, device_name: 'level-bot' })).token
}

const character = async () => (me = (await api('GET', '/character')).character)
const inventory = async () => (await api('GET', '/inventory')).items

// --- Gear --------------------------------------------------------------------

/** How good a piece of gear is. Bonus effects (crit, dodge, loot %) count a little. */
function score(item) {
  if (!item) return 0
  const fx = Object.entries(item.effects ?? {}).filter(([k]) => !['hp_pct', 'hp', 'energy', 'gold'].includes(k))
  return (item.atk ?? 0) + (item.def ?? 0) + (item.hp ?? 0) / 4 + fx.reduce((s, [, v]) => s + Number(v) * 2, 0)
}

/** Can the character wear it (level, or base attack/defence for some slots)? */
function canWear(item) {
  const have = item.requirement === 'atk' ? me.base.atk : item.requirement === 'def' ? me.base.def : me.level
  return have >= (item.level_req ?? 0)
}

/** Wears anything better than what's in its slot. Trinkets fill both trinket slots, replacing the weaker one. */
async function equipUpgrades() {
  for (let pass = 0; pass < 6; pass++) {
    const items = await inventory()
    let changed = false
    for (const slot of Object.keys(GEAR_SLOTS).map(Number)) {
      // For trinkets, compare against whichever of the two worn trinkets is weaker (or empty).
      const keys = slot === 6 ? ['trinket', 'trinket2'] : [GEAR_SLOTS[slot]]
      const key = keys.reduce((a, b) => (score(me.gear[b]) < score(me.gear[a]) ? b : a))
      const best = items.filter((r) => r.item.slot === slot && r.item.use_action === 'Wear' && canWear(r.item)).sort((a, b) => score(b.item) - score(a.item))[0]
      if (best && score(best.item) > score(me.gear[key])) {
        const name = best.item.name + (best.plus ? ` +${best.plus}` : '')
        log(`Equip ${name} (${RARITY[best.item.rarity]} ${key}, score ${score(best.item).toFixed(0)} vs ${score(me.gear[key]).toFixed(0)} for ${me.gear[key]?.name ?? 'nothing'})`)
        if (DRY_RUN) continue
        await api('POST', `/inventory/${best.item.id}/use`, { plus: best.plus ?? 0, ...(slot === 6 ? { slot: key } : {}) })
        changed = true
      }
    }
    if (!changed) return
  }
}

/** Sells gear below the keep rarity that isn't an upgrade (bound starter gear can't be sold). */
async function sellJunk() {
  let earned = 0
  for (const r of await inventory()) {
    const it = r.item
    if (it.use_action !== 'Wear' || !GEAR_SLOTS[it.slot] || it.rarity >= KEEP_RARITY || !it.sell_value || r.tradeable < 1) continue
    const worn = me.gear[GEAR_SLOTS[it.slot]]
    if (canWear(it) && score(it) > score(worn)) continue // an upgrade: keep it (equipUpgrades wears it)
    log(`${DRY_RUN ? 'Would sell' : 'Sell'} ${r.tradeable}× ${it.name} (${RARITY[it.rarity]}) for ${fmt(it.sell_value * r.tradeable)} silver`)
    if (DRY_RUN) continue
    try {
      earned += (await api('POST', '/merchant/sell', { item_id: it.id, quantity: r.tradeable })).sold.silver_earned
    } catch (e) {
      if (!(e instanceof GameError)) throw e
      log(`  couldn't sell: ${e.message}`)
    }
  }
  if (earned) log(`Sold gear for ${fmt(earned)} silver (now ${fmt(me.silver)})`)
}

// --- Potions -----------------------------------------------------------------

async function healthPotions() {
  return (await inventory()).filter((r) => r.item.key?.startsWith('potion_hp'))
}

// --- Training ----------------------------------------------------------------

/**
 * Spends silver on attack and defence at the Sensei, cheapest first, until
 * both are capped (level + 2) or it runs out. This comes before potions.
 */
async function train() {
  if (!TRAIN || DRY_RUN) return
  let trained = 0
  for (;;) {
    const options = (await api('GET', '/training')).options.filter((o) => ['atk', 'def'].includes(o.stat) && !o.maxed && o.cost <= me.silver)
    const next = options.sort((a, b) => a.cost - b.cost)[0]
    if (!next) break
    const r = await api('POST', '/training', { stat: next.stat })
    trained++
    log(`Trained ${next.label} to ${r.trained.value} for ${fmt(r.trained.cost)} silver (now ${fmt(me.silver)})`)
  }
  // Higher base stats can unlock gear that needs them.
  if (trained) await equipUpgrades()
}

/** Buys POTION_STOCK Health Potions, but only when you have none left. */
async function restock() {
  if (REST) return
  if ((await healthPotions()).length) return
  const shop = await api('GET', '/shop')
  const row = shop.merchant.find((m) => m.item.key === 'potion_hp')
  if (!row) return
  const price = row.price
  // Health potions get much dearer after the first few each day; never pay the surcharge.
  if (row.base_price && price > row.base_price) return log(`Daily Health Potion limit reached (they cost ${fmt(price)} now, normally ${fmt(row.base_price)}); resting instead`)
  const cheapLeft = shop.merchant_daily ? Math.max(0, (shop.merchant_daily.tiers.find((t) => t.multiplier > 1)?.from ?? Infinity) - 1 - shop.merchant_daily.bought_today) : Infinity
  const qty = Math.min(POTION_STOCK, cheapLeft, Math.floor(me.silver / price), 50)
  if (cheapLeft < 1) return log('Daily Health Potion limit reached; resting instead')
  if (qty < 1) return log(`Can't afford Health Potions (${fmt(price)} silver each, have ${fmt(me.silver)})`)
  await api('POST', '/shop/silver', { key: 'potion_hp', quantity: qty })
  log(`Bought ${qty}× Health Potion for ${fmt(qty * price)} silver`)
}

/** Drinks potions until health is back over HEAL_BELOW. Returns false if it ran out (or rests instead). */
async function healUp() {
  if (REST) return me.hp >= (me.max_hp * HEAL_BELOW) / 100
  while (me.hp < (me.max_hp * HEAL_BELOW) / 100) {
    let potions = await healthPotions()
    if (!potions.length) {
      await restock()
      potions = await healthPotions()
      if (!potions.length) return false
    }
    // A Greater potion only when badly hurt; the small one otherwise.
    const missing = me.max_hp - me.hp
    const pick = potions.find((r) => r.item.key === (missing > me.max_hp * 0.6 ? 'potion_hp_greater' : 'potion_hp')) ?? potions[0]
    await api('POST', `/inventory/${pick.item.id}/use`)
    log(`Drank ${pick.item.name}: ❤️ ${fmt(me.hp)}/${fmt(me.max_hp)}`)
  }
  return true
}

/**
 * Drinks an Energy Potion from your bags when you're too tired to hunt
 * (a Greater one only if a small one would be wasted or there's no small one).
 * Energy potions are never bought: they cost gold. Returns true if it drank one.
 */
async function drinkEnergy() {
  const potions = (await inventory()).filter((r) => r.item.key?.startsWith('potion_energy'))
  if (!potions.length) return false
  const missing = me.max_energy - me.energy
  const small = potions.find((r) => r.item.key === 'potion_energy')
  const greater = potions.find((r) => r.item.key === 'potion_energy_greater')
  const pick = (missing >= 100 && greater) || small || greater
  const before = me.energy
  await api('POST', `/inventory/${pick.item.id}/use`)
  await character()
  stats.energyPotions++
  log(`Drank ${pick.item.name}: ⚡ ${before} → ${me.energy}/${me.max_energy} (${pick.quantity - 1} left)`)
  return true
}

/** Waits for natural regeneration (energy, or health when out of potions). */
async function waitFor(what, enough) {
  while (!enough()) {
    const next = me.regen?.next_tick_at ? new Date(me.regen.next_tick_at).getTime() - Date.now() : 60_000
    const wait = Math.max(5_000, Math.min(65_000, next + 1500))
    log(`Waiting for ${what} (❤️ ${fmt(me.hp)}/${fmt(me.max_hp)} ⚡ ${me.energy}/${me.max_energy}), ${Math.round(wait / 1000)}s`)
    await sleep(wait)
    await character()
  }
}

// --- Hunting -----------------------------------------------------------------

const stats = { fights: 0, wins: 0, losses: 0, fled: 0, silver: 0, xp: 0, items: 0, energyPotions: 0, startLevel: 0 }

async function hunt() {
  const encounter = (await api('POST', '/hunt/search')).encounter
  const e = encounter.enemy
  const tag = `${e.name} (Lv ${e.level} ${e.rarity_name}${encounter.hp < encounter.max_hp ? `, ${fmt(encounter.hp)}/${fmt(encounter.max_hp)} HP` : ''})`
  if (encounter.odds.win < MIN_WIN) {
    await api('POST', '/hunt/flee')
    stats.fled++
    return log(`Fled from ${tag}: only ${encounter.odds.win}% to win`)
  }
  if (!encounter.can_fight) throw new GameError(encounter.reason ?? 'Cannot fight right now.')
  const r = await api('POST', '/hunt/fight')
  stats.fights++
  if (r.outcome === 'win') {
    stats.wins++
    stats.silver += r.rewards.silver
    stats.xp += r.rewards.xp
    const got = Object.values(r.rewards.items ?? {}).reduce((s, q) => s + q, 0)
    stats.items += got
    const levelUp = r.log.find((l) => l.type === 'level_up')
    log(`Won vs ${tag}: +${fmt(r.rewards.silver)} silver, +${fmt(r.rewards.xp)} xp${got ? `, ${got} item${got > 1 ? 's' : ''}` : ''}${levelUp ? ` · ${levelUp.message}` : ''}`)
    if (got) {
      await equipUpgrades()
      await sellJunk()
    }
    await train()
  } else {
    stats.losses += r.outcome === 'loss' ? 1 : 0
    log(`${r.outcome === 'loss' ? 'Lost to' : 'Broke off from'} ${tag}${r.encounter ? `, it has ${fmt(r.encounter.hp)}/${fmt(r.encounter.max_hp)} HP left` : ''}`)
    // A wounded enemy waits: heal and fight on next round (search returns it).
  }
}

function summary() {
  log(`Done: ${stats.fights} fights (${stats.wins} won, ${stats.losses} lost, ${stats.fled} fled) · +${fmt(stats.silver)} silver · +${fmt(stats.xp)} xp · ${stats.items} items · ${stats.energyPotions} energy potions drunk · level ${stats.startLevel} → ${me?.level ?? '?'}`)
}

async function main() {
  await signIn()
  await character()
  stats.startLevel = me.level
  log(`Playing as ${me.name}, level ${me.level} · ❤️ ${fmt(me.hp)}/${fmt(me.max_hp)} ⚡ ${me.energy}/${me.max_energy} · 🪙 ${fmt(me.silver)}`)
  log(`Keeping ${RARITY[KEEP_RARITY] ?? KEEP_RARITY}+ gear · fighting at ≥${MIN_WIN}% odds · healing below ${HEAL_BELOW}% by ${REST ? 'resting' : `potions (buys ${POTION_STOCK} when out)`}${TRAIN ? ' · training attack/defence first' : ''}${DRY_RUN ? ' · DRY RUN' : ''}`)
  if (me.daily_available) {
    await api('POST', '/character/daily').then(() => log('Claimed the daily reward')).catch(() => {})
  }
  await equipUpgrades()
  await sellJunk()
  await train()
  await restock()

  let refusals = 0
  while (stats.fights < MAX_HUNTS) {
    try {
      if (!(await healUp())) await waitFor(REST ? 'health (resting)' : 'health (no potions or silver)', () => me.hp >= (me.max_hp * HEAL_BELOW) / 100)
      if (me.energy < 10 && !(await drinkEnergy())) await waitFor('energy (no energy potions)', () => me.energy >= 10) // a fight costs 10
      await hunt()
      refusals = 0
    } catch (e) {
      if (!(e instanceof GameError)) throw e
      log(`Game says: ${e.message}`)
      if (++refusals >= 5) throw new Error('Refused five times in a row; stopping.')
      await character()
      await sleep(10_000)
    }
  }
  summary()
}

process.on('SIGINT', () => {
  summary()
  process.exit(0)
})

main().catch((e) => {
  console.error(`[${now()}]`, e.message)
  summary()
  process.exit(1)
})
