<script setup lang="ts">
// Opening crates: shown over the inventory when you pick "Open" on a crate.
import { computed, nextTick, onMounted, onUnmounted, ref } from 'vue'
import Icon from './Icon.vue'
import ItemArt from './ItemArt.vue'
import ItemTag from './ItemTag.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { rarityClass } from '../format'
import { isMuted, reveal, setMuted, tick, unlock, whoosh } from '../sound'
import type { ActionResult, Item } from '../api/types'

interface Tier { tier: number; crate: Item; owned: number; odds: Record<string, number>; contents: Item[] }
interface CrateInfo { tiers: Tier[]; keys: number; pity: number; pity_max: number; pity_active: boolean }
interface OpenResult extends ActionResult { item: Item; items: Item[]; reel: Item[]; index: number; pity: number; crates_left: number; keys_left: number }

const props = defineProps<{ crate: Item }>()
const emit = defineEmits<{ close: []; opened: [] }>()
const { busy, run } = useAction()

const MAX_OPEN = 50
const TILE = 128 // .reel-tile width + margins
const EASE = [0.08, 0.7, 0.12, 1] as const

/** Progress (0..1) of a CSS cubic-bezier(x1, y1, x2, y2) timing function at time t (0..1). */
function cubicBezier([x1, y1, x2, y2]: readonly number[], t: number): number {
  const bx = (s: number) => 3 * x1 * s * (1 - s) ** 2 + 3 * x2 * s * s * (1 - s) + s ** 3
  const by = (s: number) => 3 * y1 * s * (1 - s) ** 2 + 3 * y2 * s * s * (1 - s) + s ** 3
  let lo = 0, hi = 1, s = t
  for (let k = 0; k < 30; k++) {
    s = (lo + hi) / 2
    if (bx(s) < t) lo = s
    else hi = s
  }
  return by(s)
}
const info = ref<CrateInfo | null>(null)
const reel = ref<Item[]>([])
const track = ref<HTMLElement>()
const viewport = ref<HTMLElement>()
const result = ref<OpenResult | null>(null)
const spinning = ref(false)
const muted = ref(isMuted())
const skip = ref(read('crates.skip') === '1' || matchMedia('(prefers-reduced-motion: reduce)').matches)
const showContents = ref(false)
let finish: (() => void) | null = null
let raf = 0

function read(k: string) {
  try { return localStorage.getItem(k) } catch { return null }
}
function write(k: string, v: string) {
  try { localStorage.setItem(k, v) } catch { /* private mode */ }
}

const tier = computed(() => info.value?.tiers.find((t) => t.crate.id === props.crate.id) ?? null)
const owned = computed(() => tier.value?.owned ?? 0)
const keys = computed(() => info.value?.keys ?? 0)
const maxOpen = computed(() => Math.min(owned.value, keys.value, MAX_OPEN))
const choices = computed(() => [...new Set([1, 5, 10, maxOpen.value])].filter((q) => q >= 1 && q <= maxOpen.value).sort((a, b) => a - b))

/** Prizes grouped by item, rarest first. */
const prizes = computed(() => {
  const groups = new Map<number, { item: Item; count: number }>()
  for (const it of result.value?.items ?? []) {
    const g = groups.get(it.id)
    if (g) g.count++
    else groups.set(it.id, { item: it, count: 1 })
  }
  return [...groups.values()].sort((a, b) => b.item.rarity - a.item.rarity || a.item.name.localeCompare(b.item.name))
})

async function load() {
  info.value = await get<CrateInfo>('/crates')
}

function toggleMute() {
  muted.value = !muted.value
  setMuted(muted.value)
}
function toggleSkip() {
  skip.value = !skip.value
  write('crates.skip', skip.value ? '1' : '0')
}

async function open(quantity: number) {
  unlock() // audio needs a user gesture
  result.value = null
  const r = await run(() => post<OpenResult>(`/crates/${props.crate.id}/open`, { quantity }))
  if (!r) return
  emit('opened')
  if (skip.value) return done(r)
  await spin(r)
}

async function spin(r: OpenResult) {
  reel.value = r.reel
  spinning.value = true
  await nextTick()
  const el = track.value!
  el.style.transition = 'none'
  el.style.transform = 'translateX(0)'
  void el.offsetWidth
  const centre = viewport.value!.clientWidth / 2
  const target = r.index * TILE + TILE / 2 - centre + (Math.random() - 0.5) * TILE * 0.6
  const duration = 5200 + Math.random() * 800
  el.style.transition = `transform ${duration}ms cubic-bezier(${EASE.join(', ')})`
  el.style.transform = `translateX(${-target}px)`
  whoosh()

  // Tick each time a tile crosses the marker. The position is computed from the
  // same curve the CSS uses (reading it back from the page is unreliable while
  // the browser animates on the compositor), at most ~25 ticks a second.
  const started = performance.now()
  let last = Math.floor(centre / TILE)
  let lastTick = 0
  const watch = (now: number) => {
    const x = target * cubicBezier(EASE, Math.min(1, (now - started) / duration))
    const i = Math.floor((x + centre) / TILE)
    if (i !== last && now - lastTick >= 40) {
      tick()
      last = i
      lastTick = now
    }
    raf = requestAnimationFrame(watch)
  }
  raf = requestAnimationFrame(watch)

  const timer = window.setTimeout(() => finish?.(), duration + 150)
  finish = () => {
    finish = null
    clearTimeout(timer)
    cancelAnimationFrame(raf)
    el.style.transition = 'none'
    el.style.transform = `translateX(${-target}px)`
    done(r)
  }
}

function done(r: OpenResult) {
  spinning.value = false
  result.value = r
  reveal(r.item.rarity)
  load()
}

function onKey(e: KeyboardEvent) {
  if (e.key === 'Escape') spinning.value ? finish?.() : emit('close')
}

onMounted(() => {
  load()
  document.addEventListener('keydown', onKey)
})
onUnmounted(() => {
  cancelAnimationFrame(raf)
  document.removeEventListener('keydown', onKey)
})
</script>

<template>
  <div class="modal-scrim" @click.self="!spinning && emit('close')">
    <div :class="['card', 'modal', 'crate-opener', rarityClass(crate.rarity)]" role="dialog" :aria-label="`Open ${crate.name}`">
      <div class="card-head">
        <h2><ItemArt :item="crate" /> {{ crate.name }}</h2>
        <div class="row">
          <button class="icon-btn" :title="muted ? 'Sound off' : 'Sound on'" :aria-pressed="!muted" @click="toggleMute">{{ muted ? '🔇' : '🔊' }}</button>
          <button class="chat-close" aria-label="Close" :disabled="spinning" @click="emit('close')">×</button>
        </div>
      </div>

      <div class="row small muted crate-counts">
        <span><Icon name="crate" /> {{ owned }} {{ owned === 1 ? 'crate' : 'crates' }}</span>
        <span><Icon name="key" /> {{ keys }} {{ keys === 1 ? 'key' : 'keys' }}</span>
        <span v-if="info?.pity_active">Pity {{ info.pity }}/{{ info.pity_max }}</span>
      </div>

      <div ref="viewport" :class="['reel', { spinning }]">
        <div ref="track" class="reel-track">
          <div v-for="(it, i) in reel" :key="i" :class="['reel-tile', rarityClass(it.rarity)]"><ItemArt :item="it" /><span class="reel-name">{{ it.name }}</span></div>
        </div>
        <div v-if="!reel.length && !result" class="reel-empty">{{ skip ? 'Animation skipped: prizes appear straight away' : 'Choose how many to open' }}</div>
      </div>

      <div v-if="result" :class="['card', 'reveal', rarityClass(result.item.rarity)]">
        <ItemArt :item="result.item" size="lg" />
        <div>
          <div class="muted small">{{ result.items.length > 1 ? `Best of ${result.items.length}` : 'You got' }}</div>
          <h3 :class="rarityClass(result.item.rarity)" style="color: var(--rc)">{{ result.item.name }}</h3>
          <div class="small">{{ result.item.rarity_name }} {{ result.item.slot_name }}</div>
          <div class="small reveal-stats">{{ result.item.effect_lines.join(' · ') }}</div>
        </div>
      </div>
      <div v-if="result && result.items.length > 1" class="prize-list">
        <div v-for="p in prizes" :key="p.item.id" :class="['prize', rarityClass(p.item.rarity)]"><ItemArt :item="p.item" /> <ItemTag :item="p.item" /><span v-if="p.count > 1" class="qty"> ×{{ p.count }}</span></div>
      </div>

      <div class="crate-actions">
        <template v-if="spinning">
          <button class="btn btn-ghost" @click="finish?.()">Skip</button>
        </template>
        <template v-else>
          <button v-for="q in choices" :key="q" class="btn" :disabled="busy" @click="open(q)">Open {{ q === 1 ? '1' : '×' + q }}{{ q === maxOpen && q > 10 ? ' (all)' : '' }}</button>
          <span v-if="!maxOpen && info" class="muted small">{{ !owned ? 'No crates of this kind left.' : 'You need a Cache Key. Buy keys in the Shop.' }}</span>
        </template>
        <label class="ah-check skip-toggle"><input type="checkbox" :checked="skip" @change="toggleSkip" /> Skip animation</label>
      </div>

      <details v-if="tier" class="crate-odds" :open="showContents" @toggle="showContents = ($event.target as HTMLDetailsElement).open">
        <summary>
          Odds <span class="odds"><span v-for="(pct, r) in tier.odds" :key="r" :class="rarityClass(Number(r))">{{ pct }}%</span></span>
          <span class="muted small">· {{ tier.contents.length }} possible items</span>
        </summary>
        <p class="muted small">Odds by rarity, lowest first. <template v-if="info?.pity_active">{{ info.pity_max }} openings without a Legendary guarantees one.</template><template v-else>Epics drop from level 30 and Legendaries from level 65; until then their odds go to the best rarity you can get.</template></p>
        <div class="pool-list"><ItemTag v-for="i in tier.contents" :key="i.id" :item="i" /></div>
      </details>
    </div>
  </div>
</template>
