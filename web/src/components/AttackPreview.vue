<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import Icon from './Icon.vue'
import Sigil from './Sigil.vue'
import ItemTag from './ItemTag.vue'
import EnergyPotions from './EnergyPotions.vue'
import { get } from '../api/client'
import { useFlash } from '../stores/flash'
import { n, timeUntil, GEAR_SLOTS, slotLabel } from '../format'
import type { GearSlot, Item } from '../api/types'

interface Fighter { name: string; level: number; rating: number; is_bot: boolean; hp: number; max_hp: number; atk: number; def: number; base: { atk: number; def: number; max_hp: number }; gear: Record<GearSlot, Item | null>; effect_lines: string[]; shielded: boolean }
interface Chances { hit: number; dodge: number; parry: number; block: number }
interface Preview { you: Fighter; them: Fighter; them_fighting_def: number; you_fighting_atk: number; counter: { seconds: number; atk_pct: number } | null; combat: { you: Chances; them: Chances }; odds: { win: number; loss: number; draw: number; average_rounds: number; simulations: number }; stakes: { win: { silver: number; rating: number }; loss: { silver: number; rating: number } }; energy_cost: number; can_attack: boolean; reason: string | null; your_shield_until: string | null }

const props = defineProps<{ name: string; busy?: boolean }>()
const emit = defineEmits<{ attack: []; close: [] }>()
const flash = useFlash()
const p = ref<Preview | null>(null)
const slots: readonly GearSlot[] = GEAR_SLOTS

const load = async () => (p.value = await get<Preview>(`/players/${encodeURIComponent(props.name)}/preview`))
onMounted(async () => {
  try {
    await load()
  } catch (e) {
    flash.error(e)
    emit('close')
  }
})

// Which side each stat favours, for the arrows in the middle column.
const rows = computed(() => {
  if (!p.value) return []
  const { you, them } = p.value
  return [
    { label: 'Level', icon: 'xp', a: you.level, b: them.level },
    { label: 'Health', icon: 'hp', a: you.hp, b: them.hp, sub: [you.max_hp, them.max_hp] },
    { label: 'Attack', icon: 'atk', a: p.value.you_fighting_atk, b: them.atk },
    { label: 'Defence', icon: 'def', a: you.def, b: p.value.them_fighting_def, note: `${them.def} +20% defending` },
    { label: 'Rating', icon: 'rating', a: you.rating, b: them.rating },
  ]
})
// Chance to land a swing, then to avoid or soften the other side's.
const combatRows = computed(() => {
  const c = p.value?.combat
  if (!c) return []
  return ([
    ['hit', 'Hit chance', 'Chance each swing connects. Better when you out-level them.'],
    ['dodge', 'Dodge', 'Chance to sidestep a swing that would land. Grows with your defence against their attack.'],
    ['parry', 'Parry', 'Chance to turn a blow aside completely. Grows with your defence against their attack.'],
    ['block', 'Block', 'Chance to take a blow on your guard for half damage. Grows with your defence against their attack.'],
  ] as const).map(([key, label, help]) => ({ key, label, help, a: c.you[key], b: c.them[key] }))
})
const verdict = computed(() => {
  const w = p.value?.odds.win ?? 0
  return w >= 75 ? ['Strong favourite', 'good'] : w >= 50 ? ['Slight favourite', 'good'] : w >= 25 ? ['Risky', 'warn'] : ['Long shot', 'bad']
})
</script>

<template>
  <div class="modal-scrim" @click.self="emit('close')">
    <div class="card modal attack-preview" role="dialog" :aria-label="`Attack ${name}?`">
      <div class="card-head"><h2>Attack {{ name }}?</h2><button class="chat-close" aria-label="Close" @click="emit('close')">×</button></div>
      <p v-if="!p" class="muted">Sizing them up…</p>
      <template v-else>
        <p v-if="p.counter" class="small revenge-note"><Icon name="sword" /> <b>They can counter.</b> {{ p.them.name }} gets {{ p.counter.seconds }} seconds to react. If they counter, they fight with +{{ p.counter.atk_pct }}% attack and you lose your defending bonus. These odds are for no counter.</p>
        <div class="vs-head">
          <div><Sigil :name="p.you.name" /> <b>You</b></div>
          <div class="muted small">vs</div>
          <div><Sigil :name="p.them.name" /> <b>{{ p.them.name }}</b> <span v-if="p.them.is_bot" class="pill">bot</span></div>
        </div>
        <table class="data vs-table">
          <colgroup><col class="vs-side" /><col class="vs-mid" /><col class="vs-side" /></colgroup>
          <tr v-for="r in rows" :key="r.label">
            <td :class="['num', { better: r.a > r.b }]">{{ n(r.a) }}<small v-if="r.sub" class="muted"> / {{ n(r.sub[0]) }}</small></td>
            <td class="vs-label"><Icon :name="r.icon" /> {{ r.label }}<div v-if="r.note" class="muted small">{{ r.note }}</div></td>
            <td :class="['num', { better: r.b > r.a }]">{{ n(r.b) }}<small v-if="r.sub" class="muted"> / {{ n(r.sub[1]) }}</small></td>
          </tr>
          <tr v-for="s in slots" :key="s" class="vs-gear">
            <td><ItemTag v-if="p.you.gear[s]" :item="p.you.gear[s]!" /><span v-else class="muted">—</span></td>
            <td class="vs-label muted small">{{ slotLabel(s) }}</td>
            <td><ItemTag v-if="p.them.gear[s]" :item="p.them.gear[s]!" /><span v-else class="muted">—</span></td>
          </tr>
          <tr v-for="c in combatRows" :key="c.key" class="vs-combat" :title="c.help">
            <td :class="['num', { better: c.a > c.b }]">{{ c.a }}%</td>
            <td class="vs-label muted small">{{ c.label }}</td>
            <td :class="['num', { better: c.b > c.a }]">{{ c.b }}%</td>
          </tr>
          <tr v-if="p.you.effect_lines.length || p.them.effect_lines.length" class="vs-gear">
            <td class="small">{{ p.you.effect_lines.join(' · ') || '—' }}</td><td class="vs-label muted small">Bonuses</td><td class="small">{{ p.them.effect_lines.join(' · ') || '—' }}</td>
          </tr>
        </table>
        <div class="odds-bar" :title="`From ${p.odds.simulations} simulated fights`">
          <span class="o-win" :style="{ width: p.odds.win + '%' }">{{ p.odds.win >= 12 ? p.odds.win + '% win' : '' }}</span>
          <span class="o-draw" :style="{ width: p.odds.draw + '%' }">{{ p.odds.draw >= 12 ? p.odds.draw + '% draw' : '' }}</span>
          <span class="o-loss" :style="{ width: p.odds.loss + '%' }">{{ p.odds.loss >= 12 ? p.odds.loss + '% loss' : '' }}</span>
        </div>
        <p class="small"><b :class="'v-' + verdict[1]">{{ verdict[0] }}</b> <span class="muted">· {{ p.odds.win }}% win, {{ p.odds.loss }}% loss, {{ p.odds.draw }}% draw from {{ p.odds.simulations }} simulated fights (about {{ p.odds.average_rounds }} rounds).</span></p>
        <div class="stakes small">
          <div>If you win: <b class="win"><Icon name="silver" /> +{{ n(p.stakes.win.silver) }}</b> · <b class="win">+{{ p.stakes.win.rating }} rating</b> · they get an hour's shield</div>
          <div>If you lose: <b class="loss"><Icon name="silver" /> {{ n(p.stakes.loss.silver) }}</b> · <b class="loss">{{ p.stakes.loss.rating }} rating</b></div>
        </div>
        <div class="row" style="margin-top: 12px">
          <button class="btn btn-danger" :disabled="busy || !p.can_attack" @click="emit('attack')"><Icon name="skull" /> Attack ({{ p.energy_cost }} energy)</button>
          <button class="btn btn-ghost" @click="emit('close')">Not now</button>
          <span v-if="!p.can_attack" class="muted small">{{ p.reason }}</span>
        </div>
        <EnergyPotions :need="p.energy_cost" label="Too tired to attack." :busy="busy" @drank="load().catch(() => {})" />
        <p v-if="p.can_attack && p.your_shield_until" class="small v-warn" style="margin: 8px 0 0"><Icon name="shield" /> You're shielded for another {{ timeUntil(p.your_shield_until) }}. Attacking ends your shield, so others can attack you again.</p>
      </template>
    </div>
  </div>
</template>
