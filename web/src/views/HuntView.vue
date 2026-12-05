<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import Icon from '../components/Icon.vue'
import EnemyCard from '../components/EnemyCard.vue'
import BattleLog from '../components/BattleLog.vue'
import LootReveal from '../components/LootReveal.vue'
import EncounterFeed from '../components/EncounterFeed.vue'
import StatBar from '../components/StatBar.vue'
import PlayerName from '../components/PlayerName.vue'
import RaidBossCard from '../components/RaidBossCard.vue'
import RaidResults from '../components/RaidResults.vue'
import EnergyPotions from '../components/EnergyPotions.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { useFlash } from '../stores/flash'
import { useSession } from '../stores/session'
import { onNotice, liveNotices } from '../notices'
import { useRaids } from '../raids'
import { n, rarityClass, timeUntil } from '../format'
import type { ActionResult, Encounter, EncounterStrike, EncounterSummary, Enemy, InventoryRow, Item, LogEvent } from '../api/types'

interface HuntResult extends ActionResult { outcome: 'win' | 'loss' | 'draw'; enemy: Enemy; rounds: number; rewards: { silver: number; xp: number; gold?: number; items: Record<string, number> }; feed: EncounterStrike[]; encounter: Encounter | null }
/** A fight of yours someone else finished, and what you got from it (null rewards: you didn't do enough to share). */
interface Ended { id: number; enemy: Enemy; by: string | null; shared: boolean; rewards: { silver: number; xp: number; gold?: number; items?: Record<string, number>; item_names?: string[]; loot?: Item[] } | null; feed?: EncounterStrike[] }

const session = useSession()
const flash = useFlash()
const { busy, run } = useAction()
const found = ref<Encounter | null>(null)
const last = ref<HuntResult | null>(null)
/** A fight of yours that someone else finished: its results, as the server recorded them for you. */
const allyWin = ref<Ended | null>(null)
function showEnded(e: Ended) {
  const fresh = allyWin.value?.id !== e.id
  allyWin.value = e
  found.value = null
  last.value = null
  if (fresh) {
    session.refresh().catch(() => {})
    loadPotions()
  }
}
const joinable = ref<EncounterSummary[]>([])
const loaded = ref(false)
// Health potions you carry, strongest first (the inventory lists them first).
const potions = ref<InventoryRow[]>([])
// Energy a fight costs you (from the server, after pet bonuses).
const costs = ref({ fight: 10, win: 10, loss: 10, flee: 2 })

const me = computed(() => session.character)
const wounded = computed(() => !!found.value && found.value.hp < found.value.max_hp)
const together = computed(() => (found.value?.fighters.length ?? 0) > 1)
const verdict = computed(() => {
  const w = found.value?.odds.win ?? 0
  return w >= 90 ? ['Easy prey', 'good'] : w >= 65 ? ['Good odds', 'good'] : w >= 35 ? ['Risky', 'warn'] : ['Too strong for you alone', 'bad']
})
// The blow-by-blow is in the live log; your own log keeps what you got out of it.
const BLOWS = new Set(['start', 'round', 'player_hit', 'enemy_hit', 'info', 'summary', 'win'])
const spoils = (log: LogEvent[]) => log.filter((e) => !BLOWS.has(e.type))
const mark = (a: number, b: number) => (a > b ? 'better' : a < b ? 'worse' : '')

// The world boss roams here, below your own hunt.
const route = useRoute()
const { data: raids, now, load: loadRaids } = useRaids()
const boss = computed(() => (raids.value?.world?.status === 'active' ? raids.value.world : null))
const toBoss = () => document.getElementById('world-boss')?.scrollIntoView({ behavior: 'smooth', block: 'start' })
// Arriving from a "fight it on the Hunt page" link: scroll down once the boss has loaded.
watch(boss, async (b, before) => {
  if (b && !before && route.hash === '#world-boss') { await nextTick(); toBoss() }
})

async function refresh() {
  const [h, j] = await Promise.all([get<{ encounter: Encounter | null; ended: Ended | null; energy?: typeof costs.value }>('/hunt'), get<{ encounters: EncounterSummary[] }>('/encounters')])
  if (h.energy) costs.value = h.energy
  // Someone else finished a fight of yours (while you watched, or while you were away): show how it went.
  if (!h.encounter && h.ended && !busy.value) showEnded(h.ended)
  found.value = h.encounter
  joinable.value = j.encounters
}
async function loadPotions() {
  try {
    potions.value = (await get<{ items: InventoryRow[] }>('/inventory')).items.filter((r) => r.item.key?.startsWith('potion_hp'))
  } catch { /* the shortcut is a nicety */ }
}
/** Drink a health potion without leaving the fight screen; the odds update. */
async function drink(row: InventoryRow) {
  const r = await run(() => post<ActionResult>(`/inventory/${row.item.id}/use`))
  if (r) {
    flash.show('success', `You drink a ${row.item.name}.`)
    const [h] = await Promise.all([get<{ encounter: Encounter | null }>('/hunt'), loadPotions()])
    found.value = h.encounter
  }
}
async function search() {
  const r = await run(() => post<ActionResult & { encounter: Encounter }>('/hunt/search'))
  if (r) {
    allyWin.value = null
    found.value = r.encounter
    last.value = null
  }
}
async function fight() {
  const r = await run(() => post<HuntResult | (ActionResult & { outcome: 'ended'; ended: Ended })>('/hunt/fight'))
  if (r && r.outcome === 'ended') {
    // Someone else landed the killing blow just before you swung.
    showEnded(r.ended)
    loadJoinable()
  } else if (r) {
    allyWin.value = null
    last.value = r
    found.value = r.encounter
    if (!r.encounter) loadJoinable()
  }
}
async function flee() {
  const r = await run(() => post<ActionResult & { fled: Enemy }>('/hunt/flee'))
  if (r) {
    flash.show('info', together.value ? `You leave the fight against the ${r.fled.name} to the others.` : `You slip away from the ${r.fled.name}.`)
    found.value = null
    loadJoinable()
  }
}
async function help() {
  const r = await run(() => post<ActionResult & { encounter: Encounter }>('/hunt/help'))
  if (r) {
    found.value = r.encounter
    flash.show('success', 'Your call for help rings out in world chat.')
  }
}
async function join(id: number) {
  const r = await run(() => post<ActionResult & { encounter: Encounter }>(`/encounters/${id}/join`))
  if (r) {
    allyWin.value = null
    found.value = r.encounter
    last.value = null
    joinable.value = joinable.value.filter((e) => e.id !== id)
  } else loadJoinable()
}
async function loadJoinable() {
  try {
    joinable.value = (await get<{ encounters: EncounterSummary[] }>('/encounters')).encounters
  } catch { /* the list is a nicety */ }
}

// Someone joined, hit or finished your fight: catch up.
let stop: (() => void) | undefined
let poll: number | undefined
onMounted(async () => {
  await Promise.all([refresh(), loadPotions()])
  loaded.value = true
  stop = onNotice(async (note) => {
    if (note.data.event === 'won') {
      // Someone else landed the final blow: show the results. Mid-action, the action's reply (or the next check) shows them.
      if (!busy.value) await refresh()
      return
    }
    if (busy.value) return
    if (found.value) {
      const h = await get<{ encounter: Encounter | null }>('/hunt')
      found.value = h.encounter
    }
    loadJoinable()
  }, 'encounter')
  // Check in now and then: often while a fight is on screen (in case a live update is missed), rarely otherwise.
  poll = window.setInterval(() => {
    if (document.hidden || busy.value) return
    if (found.value || !liveNotices()) refresh()
    else loadJoinable()
  }, 10_000)
})
onUnmounted(() => {
  stop?.()
  clearInterval(poll)
})
</script>

<template>
  <div class="card-head"><h1>Hunting</h1>
    <button v-if="boss" type="button" class="pill boss-pill" :title="`${boss.boss.name} is roaming. Jump to the world boss.`" @click="toBoss"><Icon name="boss" /> World boss</button>
    <span class="pill">{{ costs.win === costs.loss ? `${costs.fight} energy a fight` : `Win ${costs.win} · lose ${costs.loss} energy` }} · escape or flee {{ costs.flee }}</span></div>

  <div v-if="loaded && !found" class="card">
    <p class="muted small">Search the wilds for a creature near your level. You'll see what you found and your chances before you decide to fight or flee. Searching is free; rarer creatures hit harder and carry better loot. If one is too much for you, it stays wounded and you can call for help.</p>
    <button class="btn btn-lg" :disabled="busy || !me || me.hp <= 0 || me.energy < costs.fight" @click="search">
      <Icon name="sword" /> {{ busy ? 'Searching…' : last ? 'Search again' : 'Search the wilds' }}
    </button>
    <span v-if="me && me.hp <= 0" class="muted small" style="margin-left: 10px">You are unconscious. Drink a potion or wait.</span>
    <span v-else-if="me && me.energy < costs.fight" class="muted small" style="margin-left: 10px">You need {{ costs.fight }} energy to fight. Rest or drink an energy potion.</span>
    <EnergyPotions :need="costs.fight" label="Too tired to fight." :busy="busy" style="margin-top: 10px" />
  </div>

  <div v-if="found" :class="['card', 'encounter', 'verdict-' + verdict[1]]">
    <div class="muted small">{{ together ? 'Fighting together…' : wounded ? 'Still facing…' : 'You found…' }}</div>
    <EnemyCard :enemy="found.enemy" />
    <StatBar :cur="found.hp" :max="found.max_hp" kind="hp" :label="`${found.enemy.name}'s health`" :track="found.id" class="enemy-hp" />
    <div v-if="together || found.is_public" class="fighters small">
      <div v-for="f in found.fighters" :key="f.name" class="fighter">
        <PlayerName :name="f.name" /> <span class="muted">Lv {{ f.level }}</span>
        <span v-if="f.is_finder" class="pill">found it</span>
        <span class="muted">· <Icon name="hp" /> {{ n(f.hp) }}/{{ n(f.max_hp) }} · {{ n(f.damage) }} damage dealt</span>
      </div>
      <div v-if="found.is_public" class="muted">Open to anyone who answers the call · ends {{ timeUntil(found.expires_at) }} after the last blow</div>
    </div>
    <table v-if="me" class="data compare">
      <tr><th></th><th>You</th><th>{{ found.enemy.name }}</th></tr>
      <tr><td><Icon name="hp" /> Health</td><td :class="mark(me.hp, found.hp)">{{ n(me.hp) }}<small class="muted"> / {{ n(me.max_hp) }}</small></td><td :class="mark(found.hp, me.hp)">{{ n(found.hp) }}<small v-if="wounded" class="muted"> / {{ n(found.max_hp) }}</small></td></tr>
      <tr><td><Icon name="atk" /> Attack</td><td :class="mark(me.atk, found.enemy.atk)">{{ n(me.atk) }}</td><td :class="mark(found.enemy.atk, me.atk)">{{ n(found.enemy.atk) }}</td></tr>
      <tr><td><Icon name="def" /> Defence</td><td :class="mark(me.def, found.enemy.def)">{{ n(me.def) }}</td><td :class="mark(found.enemy.def, me.def)">{{ n(found.enemy.def) }}</td></tr>
      <tr><td>Level</td><td :class="mark(me.level, found.enemy.level)">{{ me.level }}</td><td :class="mark(found.enemy.level, me.level)">{{ found.enemy.level }}</td></tr>
    </table>
    <div class="odds-bar" :title="`From ${found.odds.simulations} simulated fights at your current health`">
      <span class="o-win" :style="{ width: found.odds.win + '%' }">{{ found.odds.win >= 12 ? found.odds.win + '% win' : '' }}</span>
      <span class="o-draw" :style="{ width: found.odds.draw + '%' }">{{ found.odds.draw >= 12 ? found.odds.draw + '% escape' : '' }}</span>
      <span class="o-loss" :style="{ width: found.odds.loss + '%' }">{{ found.odds.loss >= 12 ? found.odds.loss + '% loss' : '' }}</span>
    </div>
    <p class="small"><b :class="'v-' + verdict[1]">{{ verdict[0] }}</b> <span class="muted">· {{ found.odds.win }}% you finish it, {{ found.odds.loss }}% it beats you, {{ found.odds.draw }}% it breaks off, from {{ found.odds.simulations }} simulated fights at your current health{{ wounded ? ' against its remaining health' : '' }}. Whatever damage you deal stays dealt.</span></p>
    <div class="row">
      <button :class="['btn', found.odds.win < 35 ? 'btn-danger' : '']" :disabled="busy || !found.can_fight" @click="fight"><Icon name="sword" /> {{ wounded ? 'Fight on' : 'Fight' }} <small>({{ found.energy.win === found.energy.loss ? found.energy.win : `${found.energy.win}–${found.energy.loss}` }} energy)</small></button>
      <button v-if="found.can_call_help" class="btn btn-ghost" :disabled="busy" title="Announce it in world chat so anyone can join. Your party can always join." @click="help"><Icon name="chat" /> Call for help</button>
      <button class="btn btn-ghost" :disabled="busy || (me?.energy ?? 0) < found.energy.flee" @click="flee">{{ together ? 'Leave' : 'Flee' }} <small>({{ found.energy.flee }} energy)</small></button>
      <RouterLink :to="{ path: '/character', query: { tab: 'use' }, hash: '#bags' }" class="btn btn-ghost btn-sm">Potions</RouterLink>
    </div>
    <p v-if="!found.can_fight" class="field-error">{{ found.reason }}</p>
    <!-- Below the buttons, so drinking up to full health doesn't move them. -->
    <div v-if="me && me.hp < me.max_hp" class="row potion-row small">
      <span :class="me.hp < me.max_hp * 0.5 ? 'v-warn' : 'muted'">{{ me.hp < me.max_hp * 0.5 ? "You're hurt." : 'Not at full health.' }}</span>
      <button v-for="p in potions" :key="p.item.id" class="btn btn-ghost btn-sm potion-btn" :disabled="busy" :title="`Drink ${p.item.name}`" @click="drink(p)">
        <Icon name="potion" /> {{ p.item.name }} <small class="muted">×{{ p.quantity }}</small>
      </button>
      <span v-if="!potions.length" class="muted">No health potions. <RouterLink to="/merchant">Buy some</RouterLink>.</span>
    </div>
    <EnergyPotions :need="costs.fight" label="Too tired to fight." :busy="busy" @drank="refresh()" />
    <EncounterFeed :feed="found.feed ?? []" :enemy="found.enemy.name" />
    <p v-if="together" class="muted small" style="margin: 8px 0 0">When it falls, everyone who dealt at least a tenth of its health gets full experience and their own loot roll; silver is split by damage dealt.</p>
  </div>

  <div v-if="allyWin" class="card fight fight-win ally-win" role="status">
    <EnemyCard :enemy="allyWin.enemy">
      <div class="small"><b class="win">Victory</b> · the {{ allyWin.enemy.name }} fell{{ allyWin.by ? ` to ${allyWin.by}'s blow` : '' }}<template v-if="allyWin.rewards"> · <Icon name="silver" /> {{ n(allyWin.rewards.silver) }} · <Icon name="xp" /> {{ n(allyWin.rewards.xp) }} xp<template v-if="allyWin.rewards.gold"> · <Icon name="gold" /> {{ n(allyWin.rewards.gold) }} gold</template></template></div>
    </EnemyCard>
    <template v-if="allyWin.rewards">
      <p class="small">You fought it together and share the spoils: <Icon name="silver" /> {{ n(allyWin.rewards.silver) }} silver and <Icon name="xp" /> {{ n(allyWin.rewards.xp) }} experience<template v-if="allyWin.rewards.gold">, <Icon name="gold" /> {{ n(allyWin.rewards.gold) }} gold</template>.</p>
      <LootReveal v-if="allyWin.rewards.loot?.length" :key="'ally-' + allyWin.id" :items="allyWin.rewards.loot" :counts="allyWin.rewards.items" :from="allyWin.enemy.name" />
      <p v-else-if="allyWin.rewards.item_names?.length" class="small">Loot: <b>{{ allyWin.rewards.item_names.join(', ') }}</b></p>
      <p v-else class="small muted">No loot this time.</p>
    </template>
    <p v-else class="small muted">You didn't deal enough damage to share the spoils. Deal at least a tenth of its health to earn experience and loot.</p>
    <EncounterFeed v-if="allyWin.feed?.length" :feed="allyWin.feed" :enemy="allyWin.enemy.name" />
  </div>

  <div v-if="last" :class="['card', 'fight', 'fight-' + last.outcome]">
    <EnemyCard :enemy="last.enemy">
      <div class="small">
        <b :class="{ win: last.outcome === 'win', loss: last.outcome === 'loss' }">{{ { win: 'Victory', loss: 'Beaten back', draw: 'It broke off' }[last.outcome] }}</b>
        in {{ last.rounds }} {{ last.rounds === 1 ? 'round' : 'rounds' }}
        <template v-if="last.outcome === 'win'"> · <Icon name="silver" /> {{ n(last.rewards.silver) }} · <Icon name="xp" /> {{ n(last.rewards.xp) }} xp<template v-if="last.rewards.gold"> · <Icon name="gold" /> {{ n(last.rewards.gold) }} gold</template></template>
      </div>
    </EnemyCard>
    <LootReveal :key="last.feed?.[0]?.id" :log="last.log" :items="last.log_items" :from="last.enemy.name" />
    <BattleLog :events="spoils(last.log)" :items="last.log_items" />
    <EncounterFeed v-if="!last.encounter && last.feed?.length" :feed="last.feed" :enemy="last.enemy.name" />
  </div>

  <div v-if="loaded && !found && joinable.length" class="card">
    <div class="card-head"><h2>Fights you can join</h2></div>
    <p class="muted small">Your party's fights, and anyone who called for help. Deal at least a tenth of its health to share the spoils.</p>
    <div v-for="e in joinable" :key="e.id" class="joinable row">
      <div class="grow">
        <b>{{ e.enemy.name }}</b> <span :class="['badge', rarityClass(e.enemy.rarity)]">{{ e.enemy.rarity_name }}</span> <span class="muted small">Lv {{ e.enemy.level }}</span>
        <span v-if="e.party" class="pill">party</span>
        <div class="muted small">{{ e.fighters.join(', ') }} · <Icon name="hp" /> {{ n(e.hp) }} / {{ n(e.max_hp) }}</div>
      </div>
      <button class="btn btn-sm" :disabled="busy" @click="join(e.id)"><Icon name="sword" /> Join</button>
    </div>
  </div>

  <RaidResults v-if="raids?.last_world && raids.last_world.id !== boss?.id" :raid="raids.last_world" />
  <RaidBossCard v-if="boss && raids" :raid="boss" :energy-cost="raids.energy_cost" :now="now" @struck="loadRaids(); loadPotions(); refresh()" />
  <p v-else-if="raids && !boss" class="muted small"><Icon name="boss" /> No world boss is roaming right now. A new one will appear within the hour.</p>
</template>
