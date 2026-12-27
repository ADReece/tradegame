<script setup lang="ts">
import { computed, onMounted, onUnmounted, reactive, ref } from 'vue'
import { RouterLink } from 'vue-router'
import Icon from '../components/Icon.vue'
import ItemTag from '../components/ItemTag.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { useFlash } from '../stores/flash'
import { useSession } from '../stores/session'
import { n, timeUntil } from '../format'
import type { ActionResult, Item } from '../api/types'

interface Need { item: Item | null; key: string; quantity: number; held: number }
interface Recipe { key: string; item: Item | null; level: number; silver: number; minutes: number; reagents: Need[]; locked: boolean; can_brew: number; held: number }
interface Reagent { item: Item; held: number; tier: number; expedition_only: boolean; min_minutes: number | null }
interface ActiveBuff { item: Item; effect_lines: string[]; ends_at: string }
interface Alchemy { recipes: Recipe[]; reagents: Reagent[]; buffs: ActiveBuff[]; max_active: number; tier: number; tier_levels: Record<string, number> }

const session = useSession()
const flash = useFlash()
const { busy, run } = useAction()
const v = ref<Alchemy | null>(null)
const qty = reactive<Record<string, number>>({})
const showLocked = ref(false)
const now = ref(Date.now())
let tick: number | undefined

const fmtLen = (min: number) => (min < 60 ? `${min} minutes` : min === 60 ? '1 hour' : `${min / 60} hours`)
const buffs = computed(() => v.value?.buffs.filter((b) => new Date(b.ends_at).getTime() > now.value) ?? [])
const recipes = computed(() => v.value?.recipes.filter((r) => showLocked.value || !r.locked) ?? [])
const lockedCount = computed(() => v.value?.recipes.filter((r) => r.locked).length ?? 0)
const where = (r: Reagent) => r.expedition_only
  ? (r.min_minutes ? `Expeditions of ${fmtLen(r.min_minutes)} or more` : 'Expeditions only')
  : 'Pet missions and expeditions'

function set(a: Alchemy) {
  v.value = a
  for (const r of a.recipes) qty[r.key] = Math.max(1, Math.min(qty[r.key] ?? 1, Math.max(1, r.can_brew)))
}
async function load() {
  set(await get<Alchemy>('/alchemy'))
}
async function brew(r: Recipe) {
  const quantity = Math.max(1, Math.min(50, qty[r.key] || 1))
  const res = await run(() => post<ActionResult & { alchemy: Alchemy }>('/alchemy/brew', { recipe: r.key, quantity }))
  if (res) {
    flash.show('success', `Brewed ${quantity > 1 ? quantity + '× ' : ''}${r.item?.name ?? 'an elixir'}.`)
    set(res.alchemy)
  }
}
async function drink(r: Recipe) {
  if (!r.item) return
  const res = await run(() => post<ActionResult>(`/inventory/${r.item!.id}/use`))
  if (res) {
    flash.show('success', res.log.map((e) => e.message).filter(Boolean).join(' ') || `You drink ${r.item.name}.`)
    await load()
  }
}

onMounted(() => {
  load()
  tick = window.setInterval(() => (now.value = Date.now()), 15000)
})
onUnmounted(() => clearInterval(tick))
</script>

<template>
  <div class="card-head"><h1>Alchemy</h1><span class="pill"><Icon name="silver" /> {{ n(session.character?.silver) }} silver</span></div>
  <p class="muted">Brew herbs and reagents into elixirs that make you stronger for a while. Pets bring common herbs home from <RouterLink to="/pets">missions</RouterLink>; the rarer reagents come from <RouterLink to="/expedition">expeditions</RouterLink>, and the rarest only from long ones. Elixirs can be traded and sold like any other item.</p>

  <div v-if="v" class="card">
    <div class="card-head">
      <h2>Elixirs at work <span class="muted small">{{ buffs.length }} / {{ v.max_active }}</span></h2>
    </div>
    <p v-if="!buffs.length" class="muted small" style="margin: 0">None right now. Drinking the same elixir again restarts its clock. Up to {{ v.max_active }} different elixirs can work at once.</p>
    <div v-else class="buff-list">
      <div v-for="b in buffs" :key="b.item.id" class="buff-chip">
        <ItemTag :item="b.item" />
        <span class="small">{{ b.effect_lines.join(', ') }}</span>
        <span class="muted small">{{ timeUntil(b.ends_at, now) }} left</span>
      </div>
    </div>
  </div>

  <div v-if="v" class="card">
    <div class="card-head">
      <h2>Recipes</h2>
      <label v-if="lockedCount" class="small muted"><input v-model="showLocked" type="checkbox" /> Show {{ lockedCount }} for higher levels</label>
    </div>
    <div v-for="r in recipes" :key="r.key" :class="['recipe-row', { locked: r.locked }]">
      <div>
        <div><ItemTag v-if="r.item" :item="r.item" /> <span v-if="r.held" class="muted small">×{{ r.held }} in bags</span></div>
        <div class="small">{{ r.item?.buff ? r.item.effect_lines.slice(0, -1).join(', ') : '' }} <span class="muted">· {{ fmtLen(r.minutes) }}</span></div>
        <div v-if="r.locked" class="small v-warn">Brew from level {{ r.level }}</div>
      </div>
      <div class="recipe-needs">
        <span v-for="need in r.reagents" :key="need.key" :class="{ short: need.held < need.quantity }">
          <template v-if="need.item"><ItemTag :item="need.item" /></template><template v-else>{{ need.key }}</template>
          {{ need.held }}/{{ need.quantity }}
        </span>
        <span v-if="r.silver"><Icon name="silver" /> {{ n(r.silver) }}</span>
      </div>
      <div class="recipe-actions">
        <template v-if="!r.locked">
          <input v-model.number="qty[r.key]" type="number" min="1" :max="Math.max(1, Math.min(50, r.can_brew))" aria-label="How many to brew" />
          <button class="btn btn-sm" :disabled="busy || r.can_brew < 1" :title="r.can_brew < 1 ? 'You are missing reagents or silver' : ''" @click="brew(r)">Brew</button>
        </template>
        <button v-if="r.held" class="btn btn-ghost btn-sm" :disabled="busy" @click="drink(r)">Drink</button>
      </div>
    </div>
  </div>

  <div v-if="v" class="card">
    <h2>Reagents</h2>
    <p class="muted small">You find reagents for your level: more kinds open up at level {{ v.tier_levels['2'] }} and level {{ v.tier_levels['3'] }}.</p>
    <div class="reagent-grid">
      <div v-for="r in v.reagents" :key="r.item.id" :class="{ muted: r.tier > v.tier }" :title="r.tier > v.tier ? `Found from level ${v.tier_levels[r.tier]}` : where(r)">
        <ItemTag :item="r.item" />
        <span class="small"><b>{{ r.held }}</b> <span class="muted">· {{ r.tier > v.tier ? `level ${v.tier_levels[r.tier]}+` : where(r) }}</span></span>
      </div>
    </div>
  </div>
</template>
