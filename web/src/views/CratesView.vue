<script setup lang="ts">
import { nextTick, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import Icon from '../components/Icon.vue'
import ItemArt from '../components/ItemArt.vue'
import ItemTag from '../components/ItemTag.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { n, rarityClass, timeAgo } from '../format'
import type { ActionResult, Item } from '../api/types'

interface Tier { tier: number; crate: Item; owned: number; odds: Record<string, number>; contents: Item[] }
interface CrateInfo { tiers: Tier[]; keys: number; pity: number; pity_max: number; dust: number; forge: { item: Item; cost: number }[]; recent_pulls: { player: string; item: Item; at: string }[] }
interface OpenResult extends ActionResult { item: Item; reel: Item[]; index: number; pity: number }

const info = ref<CrateInfo | null>(null)
const { busy, run } = useAction()
const reel = ref<Item[]>([])
const track = ref<HTMLElement>()
const viewport = ref<HTMLElement>()
const won = ref<Item | null>(null)
const spinning = ref(false)
const TILE = 128 // .reel-tile width + margins

const load = async () => (info.value = await get<CrateInfo>('/crates'))
onMounted(load)

async function open(t: Tier) {
  won.value = null
  const r = await run(() => post<OpenResult>(`/crates/${t.crate.id}/open`))
  if (!r) return
  reel.value = r.reel
  spinning.value = true
  await nextTick()
  const el = track.value!
  el.style.transition = 'none'
  el.style.transform = 'translateX(0)'
  void el.offsetWidth
  const reduce = matchMedia('(prefers-reduced-motion: reduce)').matches
  const duration = reduce ? 0 : 5200 + Math.random() * 800
  const target = r.index * TILE + TILE / 2 - viewport.value!.clientWidth / 2 + (Math.random() - 0.5) * TILE * 0.6
  el.style.transition = `transform ${duration}ms cubic-bezier(0.08, 0.7, 0.12, 1)`
  el.style.transform = `translateX(${-target}px)`
  setTimeout(() => { spinning.value = false; won.value = r.item; load() }, duration + 200)
}
async function forge(item: Item) {
  if (!confirm(`Forge ${item.name}?`)) return
  if (await run(() => post<ActionResult>(`/forge/${item.id}`))) { won.value = item; load() }
}
</script>

<template>
  <div class="card-head"><h1>Crates</h1><span class="row"><span class="pill"><Icon name="key" /> {{ info?.keys ?? 0 }} keys</span><span class="pill"><Icon name="dust" /> {{ n(info?.dust) }} dust</span></span></div>
  <div v-if="info" :class="['card', { spinning }]">
    <div ref="viewport" class="reel">
      <div ref="track" class="reel-track">
        <div v-for="(it, i) in reel" :key="i" :class="['reel-tile', rarityClass(it.rarity)]"><ItemArt :item="it" /><span class="reel-name">{{ it.name }}</span></div>
      </div>
      <div v-if="!reel.length" class="reel-empty">Pick a crate to open</div>
    </div>
    <div v-if="won" :class="['card', 'reveal', rarityClass(won.rarity)]">
      <ItemArt :item="won" size="lg" />
      <div><div class="muted small">You got</div><h3 :class="rarityClass(won.rarity)" style="color: var(--rc)">{{ won.name }}</h3>
        <div class="small">{{ won.rarity_name }} {{ won.slot_name }}</div>
        <div class="small reveal-stats"><span v-for="l in won.effect_lines" :key="l">{{ l }}. </span></div></div>
    </div>
    <div class="crate-buttons">
      <button v-for="t in info.tiers" :key="t.tier" type="button" :class="['crate-btn', rarityClass(t.crate.rarity), { 'is-empty': !t.owned }]" :disabled="busy || spinning || !t.owned || !info.keys" @click="open(t)">
        <ItemArt :item="t.crate" /><span class="name">{{ t.crate.name }}</span><span class="count">You have <b>{{ t.owned }}</b></span>
        <span class="odds"><span v-for="(pct, r) in t.odds" :key="r" :class="rarityClass(Number(r))">{{ pct }}%</span></span>
      </button>
    </div>
    <div class="pity" style="margin-top: 14px"><span class="small muted">Pity</span>
      <div class="bar bar-xp"><span class="bar-fill" :style="{ width: Math.round((info.pity / info.pity_max) * 100) + '%' }"></span><span class="bar-text">{{ info.pity }} / {{ info.pity_max }}</span></div></div>
    <p v-if="!info.tiers.some((t) => t.owned)" class="muted small">You have no crates. Hunt for them, or buy a Gilded Cache in the <RouterLink to="/shop">shop</RouterLink>.</p>
    <p v-else-if="!info.keys" class="muted small">You need a key. <RouterLink to="/shop">Buy keys with gold</RouterLink>.</p>
  </div>
  <div v-if="info" class="grid-2">
    <div class="card">
      <h2>What is inside</h2>
      <p class="muted small">Odds are for Uncommon / Rare / Epic / Legendary / Mythic. Higher tiers hold everything lower tiers do, plus their own exclusives. {{ info.pity_max }} openings without a Legendary guarantees one.</p>
      <template v-for="t in info.tiers" :key="t.tier">
        <h3 :class="rarityClass(t.crate.rarity)" style="color: var(--rc)">{{ t.crate.name }} <span class="muted small">{{ t.contents.length }} possible items</span></h3>
        <div class="pool-list"><ItemTag v-for="i in t.contents.filter((i) => i.rarity >= 5 && i.crate_tier === t.tier)" :key="i.id" :item="i" /></div>
      </template>
    </div>
    <div class="card">
      <h2>Recent big pulls</h2>
      <p v-if="!info.recent_pulls.length" class="muted">No Legendary pulls yet. Be the first.</p>
      <div v-else class="showcase"><div v-for="(p, i) in info.recent_pulls" :key="i" :class="['pull', rarityClass(p.item.rarity)]"><b>{{ p.player }}</b> pulled <ItemTag :item="p.item" /><div class="muted small">{{ timeAgo(p.at) }}</div></div></div>
    </div>
  </div>
  <div v-if="info" class="card">
    <div class="card-head"><h2>The Forge</h2><span class="pill"><Icon name="dust" /> {{ n(info.dust) }} dust</span></div>
    <p class="muted small">Salvage unwanted gear, pets and trinkets from your inventory into dust, then forge the exact Legendary or Mythic you want.</p>
    <div class="grid">
      <div v-for="f in info.forge" :key="f.item.id" :class="['card', 'item-card', rarityClass(f.item.rarity)]">
        <div class="item-card-top"><ItemArt :item="f.item" /><div class="item-card-title"><ItemTag :item="f.item" /><div class="muted small">{{ f.item.effect_lines.join(', ') }}</div></div></div>
        <div class="item-card-actions"><button class="btn btn-sm" :disabled="busy || info.dust < f.cost" @click="forge(f.item)"><Icon name="dust" /> {{ n(f.cost) }}</button></div>
      </div>
    </div>
  </div>
</template>
