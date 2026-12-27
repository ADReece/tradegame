<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import Icon from '../components/Icon.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { askConfirm } from '../confirm'
import { useFlash } from '../stores/flash'
import { useSession } from '../stores/session'
import { n, timeUntil } from '../format'
import type { ActionResult } from '../api/types'

interface Length { minutes: number; gold: number; silver: number; discount_pct: number; crate_pct: number }
interface Rewards { silver: number; xp: number; items: Record<string, number>; item_names?: Record<string, string>; recalled?: boolean; minutes?: number }
interface Trip { id: number; minutes: number; currency: 'gold' | 'silver'; cost: number; started_at: string; ends_at: string; status: 'away' | 'back' | 'returned' | 'recalled'; rewards: Rewards | null }
interface Expeditions { durations: Length[]; gold_per_hour: number; gold_price: number; current: Trip | null; recent: Trip[]; cannot_start: string | null; recall_pct: number; reagent_tier: number }

const session = useSession()
const flash = useFlash()
const { busy, run } = useAction()
const v = ref<Expeditions | null>(null)
const pick = ref<number>(480)
const now = ref(Date.now())
let tick: number | undefined

const fmtLen = (min: number) => (min < 60 ? `${min} minutes` : min === 60 ? '1 hour' : `${min / 60} hours`)
const chosen = computed(() => v.value?.durations.find((d) => d.minutes === pick.value) ?? null)
const gold = computed(() => session.character?.gold ?? 0)
const silver = computed(() => session.character?.silver ?? 0)
const current = computed(() => v.value?.current ?? null)
const isBack = computed(() => !!current.value && new Date(current.value.ends_at).getTime() <= now.value)
const progress = computed(() => {
  const t = current.value
  if (!t) return 0
  return Math.min(100, Math.max(0, 100 - ((new Date(t.ends_at).getTime() - now.value) / (t.minutes * 60000)) * 100))
})
const lootLine = (r: Rewards) => [
  `${n(r.silver)} silver`,
  r.xp ? `${n(r.xp)} xp` : '',
  ...Object.entries(r.items).map(([id, q]) => `${q > 1 ? q + '× ' : ''}${r.item_names?.[id] ?? 'an item'}`),
].filter(Boolean).join(', ')

async function load() {
  v.value = await get<Expeditions>('/expedition')
  if (!v.value.durations.some((d) => d.minutes === pick.value)) pick.value = v.value.durations[0]?.minutes ?? 60
}

async function start(currency: 'gold' | 'silver') {
  const d = chosen.value
  if (!d) return
  const price = currency === 'gold' ? `${n(d.gold)} gold` : `${n(d.silver)} silver`
  const yes = await askConfirm({
    title: `Set off for ${fmtLen(d.minutes)}?`,
    body: `This costs ${price}. Until you're back you can't hunt, raid, attack, counter or train, and nobody can attack you. Markets, crates, the workshop, alchemy and pets stay open.`,
    warning: 'Coming home early gives no refund.',
    action: 'Set off',
  })
  if (!yes) return
  const r = await run(() => post<ActionResult & { expedition: Trip }>('/expedition', { minutes: d.minutes, currency }))
  if (r) {
    flash.show('info', `You set off on a ${fmtLen(d.minutes)} expedition. Safe travels!`)
    await load()
  }
}

async function home(early: boolean) {
  if (early) {
    const yes = await askConfirm({
      title: 'Come home early?',
      body: `You keep only ${v.value?.recall_pct ?? 50}% of what you've found so far, and there is no refund.`,
      action: 'Come home',
      danger: true,
    })
    if (!yes) return
  }
  const r = await run(() => post<ActionResult & { rewards: Rewards; expeditions: Expeditions }>('/expedition/home', { early }))
  if (r) {
    flash.show('success', `${early ? 'Home early' : 'Home'} with ${lootLine(r.rewards)}.`, 9000)
    v.value = r.expeditions
  }
}

onMounted(() => {
  load()
  tick = window.setInterval(() => (now.value = Date.now()), 15000)
})
onUnmounted(() => clearInterval(tick))
</script>

<template>
  <div class="card-head"><h1>Expedition</h1><span class="pill"><Icon name="gold" /> {{ n(gold) }} gold</span></div>
  <p class="muted">Head out into the wilds while you're away from the game. You'll come back with herbs and reagents for <RouterLink to="/alchemy">alchemy</RouterLink> (long trips find the rarest ones), plus silver, experience and sometimes a crate. While you're away nobody can attack you, but you can't hunt, raid, attack, counter or train. The markets, crates, the workshop, alchemy and your pets stay open.</p>

  <div v-if="v && current" class="card">
    <div class="card-head">
      <h2><Icon name="compass" /> {{ isBack ? 'You are back' : 'On an expedition' }}</h2>
      <span class="muted small">{{ fmtLen(current.minutes) }} · paid {{ n(current.cost) }} {{ current.currency }}</span>
    </div>
    <div class="exp-away">
      <div class="mission-bar"><span :style="{ width: progress + '%' }"></span></div>
      <template v-if="isBack">
        <p class="win" style="margin: 0">Your expedition is over. Collect what you found.</p>
        <div><button class="btn" :disabled="busy" @click="home(false)"><Icon name="bag" /> Collect and come home</button></div>
      </template>
      <template v-else>
        <p style="margin: 0">Back in <b>{{ timeUntil(current.ends_at, now) }}</b> ({{ new Date(current.ends_at).toLocaleString('en-GB', { weekday: 'short', hour: '2-digit', minute: '2-digit' }) }}).</p>
        <div><button class="btn btn-ghost btn-sm" :disabled="busy" @click="home(true)">Come home early</button> <span class="muted small">You keep {{ v.recall_pct }}% of what's been found so far. No refund.</span></div>
      </template>
    </div>
  </div>

  <div v-if="v && !current" class="card">
    <h2>Plan an expedition</h2>
    <p class="muted small" style="margin: 0">{{ v.gold_per_hour }} gold an hour, or the same in silver at the exchange price ({{ n(v.gold_price) }} silver per gold). Long trips are cheaper per hour.</p>
    <div class="exp-lengths" role="radiogroup" aria-label="Expedition length">
      <button v-for="d in v.durations" :key="d.minutes" type="button" role="radio" :aria-checked="pick === d.minutes" :class="['exp-length', { active: pick === d.minutes }]" @click="pick = d.minutes">
        <b>{{ fmtLen(d.minutes) }}</b>
        <span><Icon name="gold" /> {{ n(d.gold) }}</span>
        <span class="muted small"><Icon name="silver" /> {{ n(d.silver) }}</span>
        <span v-if="d.discount_pct" class="deal">{{ d.discount_pct }}% off</span>
        <span v-if="d.crate_pct" class="muted small">{{ d.crate_pct }}% crate chance</span>
      </button>
    </div>
    <p v-if="v.cannot_start" class="v-warn small">{{ v.cannot_start }}</p>
    <div v-if="chosen" class="exp-pay">
      <button class="btn" :disabled="busy || !!v.cannot_start || gold < chosen.gold" @click="start('gold')"><Icon name="gold" /> Pay {{ n(chosen.gold) }} gold</button>
      <button class="btn btn-ghost" :disabled="busy || !!v.cannot_start || silver < chosen.silver" @click="start('silver')"><Icon name="silver" /> Pay {{ n(chosen.silver) }} silver</button>
      <span v-if="gold < chosen.gold && silver < chosen.silver" class="muted small">You can't afford this one yet.</span>
    </div>
  </div>

  <div v-if="v?.recent.length" class="card">
    <h2>Past expeditions</h2>
    <div v-for="t in v.recent" :key="t.id" class="small" style="padding: 4px 0">
      <b>{{ fmtLen(t.minutes) }}</b> <span v-if="t.status === 'recalled'" class="pill">came home early</span>
      <span class="muted"> · </span>{{ t.rewards ? lootLine(t.rewards) : '' }}
    </div>
  </div>
</template>
