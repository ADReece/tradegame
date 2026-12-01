<script setup lang="ts">
import { computed, onMounted, onUnmounted, reactive, ref } from 'vue'
import Icon from '../components/Icon.vue'
import ItemTag from '../components/ItemTag.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { useFlash } from '../stores/flash'
import { useSession } from '../stores/session'
import { copyFields, copyKey, copyName, n, timeUntil } from '../format'
import type { ActionResult, Item } from '../api/types'

interface Pet { where: 'worn' | 'bags'; quantity: number; item: Item; plus: number; pet_level: number; pet_xp: number; maxed: boolean; too_high: boolean; xp_next: number | null; level_cost: number | null; next: { atk: number; def: number; hp: number; effect_lines: string[] } | null }
interface Rewards { silver: number; gold: number; pet_xp: number; items: Record<string, number>; item_names?: Record<string, string>; pet_level?: number; levels_gained?: number }
interface Mission { id: number; pet: Item; minutes: number; ends_at: string; status: 'away' | 'back' | 'collected'; rewards: Rewards | null }
interface Pets { pets: Pet[]; missions: Mission[]; durations: number[]; max_missions: number; max_level: number; gold: number }

const session = useSession()
const flash = useFlash()
const { busy, run } = useAction()
const v = ref<Pets | null>(null)
const length = reactive<Record<string, number>>({})
const now = ref(Date.now())
let tick: number | undefined

const gold = computed(() => session.character?.gold ?? v.value?.gold ?? 0)
const away = computed(() => v.value?.missions.filter((m) => m.status !== 'collected') ?? [])
const recent = computed(() => v.value?.missions.filter((m) => m.status === 'collected').slice(0, 5) ?? [])
const backCount = computed(() => away.value.filter((m) => m.status === 'back' || new Date(m.ends_at).getTime() <= now.value).length)
const slotsFree = computed(() => (v.value?.max_missions ?? 0) - away.value.length)
const fmtLen = (min: number) => (min < 60 ? `${min} minutes` : min === 60 ? '1 hour' : `${min / 60} hours`)
const progress = (m: Mission) => Math.min(100, Math.max(0, 100 - ((new Date(m.ends_at).getTime() - now.value) / (m.minutes * 60000)) * 100))
const gain = (p: Pet, s: 'atk' | 'def' | 'hp') => (p.next ? p.next[s] - p.item[s] : 0)
const lootLine = (r: Rewards) => [
  `${n(r.silver)} silver`,
  r.gold ? `${r.gold} gold` : '',
  ...Object.entries(r.items).map(([id, q]) => `${q > 1 ? q + '× ' : ''}${r.item_names?.[id] ?? 'an item'}`),
  `${r.pet_xp} pet xp`,
].filter(Boolean).join(', ')

// Every pet gets a default mission length (4 hours), including copies that just came back.
function setPets(p: Pets) {
  v.value = p
  for (const pet of p.pets) length[copyKey(pet.item)] ??= p.durations[3] ?? p.durations[0]
}
async function load() {
  setPets(await get<Pets>('/pets'))
}
async function levelUp(p: Pet) {
  const body = p.where === 'worn' ? { slot: 'pet' } : { item_id: p.item.id, ...copyFields(p.item) }
  const r = await run(() => post<ActionResult & { levelled: { item: Item; to: number; gold: number }; pets: Pets }>('/pets/level', body))
  if (r) {
    flash.show('success', `${r.levelled.item.name} is now level ${r.levelled.to} (${r.levelled.gold} gold).`)
    setPets(r.pets)
  }
}
async function send(p: Pet) {
  const minutes = length[copyKey(p.item)]
  const r = await run(() => post<ActionResult & { pets: Pets }>('/pets/missions', { item_id: p.item.id, ...copyFields(p.item), minutes }))
  if (r) {
    const adj = minutes < 60 ? `${minutes}-minute` : `${minutes / 60}-hour`
    flash.show('info', `${copyName(p.item)} sets off on a ${adj} adventure.`)
    setPets(r.pets)
  }
}
async function collect() {
  const r = await run(() => post<ActionResult & { collected: { pet: Item; rewards: Rewards }[]; pets: Pets }>('/pets/missions/collect'))
  if (!r) return
  for (const c of r.collected) {
    const lv = c.rewards.levels_gained ? ` It grew to level ${c.rewards.pet_level}!` : ''
    flash.show('success', `${c.pet.name} is back with ${lootLine(c.rewards)}.${lv}`, 9000)
  }
  if (!r.collected.length) flash.show('info', 'Nobody is back yet.')
  setPets(r.pets)
}
onMounted(() => {
  load()
  tick = window.setInterval(() => (now.value = Date.now()), 15000)
})
onUnmounted(() => clearInterval(tick))
</script>

<template>
  <div class="card-head"><h1>Pets</h1><span class="pill"><Icon name="gold" /> {{ n(gold) }} gold</span></div>
  <p class="muted">A pet's strength comes from its rarity and its level: a Legendary is always stronger than a Common of the same level. New pets arrive a little below your level, and a pet can never be above you, so it grows as you do. Level pets up by wearing them while you hunt, by sending spare ones on missions (they also bring back silver, gear, potions, sometimes a crate or gold), or with gold: each level costs its number in gold, less any pet experience already earned toward it.</p>

  <div v-if="v" class="card">
    <div class="card-head">
      <h2>Missions <span class="muted small">{{ away.length }} / {{ v.max_missions }}</span></h2>
      <button class="btn btn-sm" :disabled="busy || !backCount" @click="collect"><Icon name="bag" /> Collect{{ backCount ? ` (${backCount})` : '' }}</button>
    </div>
    <p v-if="!away.length" class="muted small">No pets are out. Send a spare pet from your bags below.</p>
    <div v-for="m in away" :key="m.id" class="mission-row">
      <ItemTag :item="m.pet" />
      <div class="mission-bar"><span :style="{ width: progress(m) + '%' }"></span></div>
      <span class="small" :class="new Date(m.ends_at).getTime() <= now ? 'win' : 'muted'">{{ new Date(m.ends_at).getTime() <= now ? 'Back! Collect it' : timeUntil(m.ends_at, now) + ' left' }}</span>
    </div>
    <div v-if="recent.length" class="mission-recent">
      <div class="muted small">Recently back</div>
      <div v-for="m in recent" :key="m.id" class="small"><ItemTag :item="m.pet" /> <span class="muted">· {{ fmtLen(m.minutes) }} ·</span> {{ m.rewards ? lootLine(m.rewards) : '' }}</div>
    </div>
  </div>

  <div v-if="v" class="card">
    <h2>Your pets</h2>
    <p v-if="!v.pets.length" class="muted small">You don't have any pets yet. They drop while hunting and come from crates.</p>
    <div v-for="p in v.pets" :key="p.where + copyKey(p.item)" class="pet-row">
      <div class="pet-main">
        <div><ItemTag :item="p.item" /> <span v-if="p.where === 'worn'" class="pill">worn</span><span v-else-if="p.quantity > 1" class="muted small"> ×{{ p.quantity }}</span></div>
        <div class="small muted">Level {{ p.pet_level }} · {{ p.pet_xp }} / {{ p.xp_next }} pet xp<template v-if="p.too_high"> · <span class="v-warn">above your level: you can't wear it yet</span></template><template v-else-if="p.maxed"> · at your level (it grows when you do)</template></div>
        <div class="pet-xp"><span :style="{ width: Math.min(100, (p.pet_xp / (p.xp_next || 1)) * 100) + '%' }"></span></div>
        <div v-if="p.next" class="small muted">Level {{ p.pet_level + 1 }}:
          <template v-if="gain(p, 'atk')"><Icon name="atk" />+{{ gain(p, 'atk') }} </template>
          <template v-if="gain(p, 'def')"><Icon name="def" />+{{ gain(p, 'def') }} </template>
          <template v-if="gain(p, 'hp')"><Icon name="hp" />+{{ gain(p, 'hp') }} </template>
          <template v-if="p.next.effect_lines.length"> · {{ p.next.effect_lines.join(', ') }}</template>
        </div>
      </div>
      <div class="pet-actions">
        <button v-if="!p.maxed" class="btn btn-sm" :disabled="busy || gold < (p.level_cost ?? 0)" @click="levelUp(p)">
          <Icon name="gold" /> {{ p.level_cost }} · Train{{ p.where === 'bags' && p.quantity > 1 ? ' one' : '' }}
        </button>
        <template v-if="p.where === 'bags'">
          <select v-model.number="length[copyKey(p.item)]" aria-label="Mission length">
            <option v-for="d in v.durations" :key="d" :value="d">{{ fmtLen(d) }}</option>
          </select>
          <button class="btn btn-ghost btn-sm" :disabled="busy || slotsFree <= 0" :title="slotsFree <= 0 ? 'All mission slots are in use' : ''" @click="send(p)">Send on mission</button>
        </template>
        <span v-else class="muted small">Take it off to send it on a mission.</span>
      </div>
    </div>
  </div>
</template>
