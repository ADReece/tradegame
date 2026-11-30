<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import Icon from '../components/Icon.vue'
import EnemyCard from '../components/EnemyCard.vue'
import BattleLog from '../components/BattleLog.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { useFlash } from '../stores/flash'
import { useSession } from '../stores/session'
import { n } from '../format'
import type { ActionResult, Enemy } from '../api/types'

interface Encounter {
  enemy: Enemy
  odds: { win: number; loss: number; draw: number; average_rounds: number; simulations: number }
  energy: { win: number; loss: number; draw: number; flee: number }
  can_fight: boolean
  reason: string | null
}
interface HuntResult extends ActionResult { outcome: 'win' | 'loss' | 'draw'; enemy: Enemy; rounds: number; rewards: { silver: number; xp: number; items: Record<string, number> } }

const session = useSession()
const flash = useFlash()
const { busy, run } = useAction()
const found = ref<Encounter | null>(null)
const last = ref<HuntResult | null>(null)
const loaded = ref(false)

const me = computed(() => session.character)
const verdict = computed(() => {
  const w = found.value?.odds.win ?? 0
  return w >= 90 ? ['Easy prey', 'good'] : w >= 65 ? ['Good odds', 'good'] : w >= 35 ? ['Risky', 'warn'] : ['Too strong for you', 'bad']
})
const mark = (a: number, b: number) => (a > b ? 'better' : a < b ? 'worse' : '')

async function search() {
  const r = await run(() => post<ActionResult & { encounter: Encounter }>('/hunt/search'))
  if (r) {
    found.value = r.encounter
    last.value = null
  }
}
async function fight() {
  const r = await run(() => post<HuntResult>('/hunt/fight'))
  if (r) {
    last.value = r
    found.value = null
  }
}
async function flee() {
  const r = await run(() => post<ActionResult & { fled: Enemy }>('/hunt/flee'))
  if (r) {
    flash.show('info', `You slip away from the ${r.fled.name}.`)
    found.value = null
  }
}
onMounted(async () => {
  found.value = (await get<{ encounter: Encounter | null }>('/hunt')).encounter
  loaded.value = true
})
</script>

<template>
  <div class="card-head"><h1>Hunting</h1><span class="pill">Win 5 · lose 8 · escape or flee 2 energy</span></div>

  <div v-if="loaded && !found" class="card">
    <p class="muted small">Search the wilds for a creature near your level. You'll see what you found and your chances before you decide to fight or flee. Searching is free; rarer creatures hit harder and carry better loot.</p>
    <button class="btn btn-lg" :disabled="busy || !me || me.hp <= 0 || me.energy < 5" @click="search">
      <Icon name="sword" /> {{ busy ? 'Searching…' : last ? 'Search again' : 'Search the wilds' }}
    </button>
    <span v-if="me && me.hp <= 0" class="muted small" style="margin-left: 10px">You are unconscious. Drink a potion or wait.</span>
    <span v-else-if="me && me.energy < 5" class="muted small" style="margin-left: 10px">You are too tired to fight. Rest or drink an energy potion.</span>
  </div>

  <div v-if="found" :class="['card', 'encounter', 'verdict-' + verdict[1]]">
    <div class="muted small">You found…</div>
    <EnemyCard :enemy="found.enemy" />
    <table v-if="me" class="data compare">
      <tr><th></th><th>You</th><th>{{ found.enemy.name }}</th></tr>
      <tr><td><Icon name="hp" /> Health</td><td :class="mark(me.hp, found.enemy.hp)">{{ n(me.hp) }}<small class="muted"> / {{ n(me.max_hp) }}</small></td><td :class="mark(found.enemy.hp, me.hp)">{{ n(found.enemy.hp) }}</td></tr>
      <tr><td><Icon name="atk" /> Attack</td><td :class="mark(me.atk, found.enemy.atk)">{{ n(me.atk) }}</td><td :class="mark(found.enemy.atk, me.atk)">{{ n(found.enemy.atk) }}</td></tr>
      <tr><td><Icon name="def" /> Defence</td><td :class="mark(me.def, found.enemy.def)">{{ n(me.def) }}</td><td :class="mark(found.enemy.def, me.def)">{{ n(found.enemy.def) }}</td></tr>
      <tr><td>Level</td><td :class="mark(me.level, found.enemy.level)">{{ me.level }}</td><td :class="mark(found.enemy.level, me.level)">{{ found.enemy.level }}</td></tr>
    </table>
    <div class="odds-bar" :title="`From ${found.odds.simulations} simulated fights at your current health`">
      <span class="o-win" :style="{ width: found.odds.win + '%' }">{{ found.odds.win >= 12 ? found.odds.win + '% win' : '' }}</span>
      <span class="o-draw" :style="{ width: found.odds.draw + '%' }">{{ found.odds.draw >= 12 ? found.odds.draw + '% escape' : '' }}</span>
      <span class="o-loss" :style="{ width: found.odds.loss + '%' }">{{ found.odds.loss >= 12 ? found.odds.loss + '% loss' : '' }}</span>
    </div>
    <p class="small"><b :class="'v-' + verdict[1]">{{ verdict[0] }}</b> <span class="muted">· {{ found.odds.win }}% win, {{ found.odds.loss }}% loss, {{ found.odds.draw }}% it escapes, from {{ found.odds.simulations }} simulated fights at your current health.</span></p>
    <p v-if="me && me.hp < me.max_hp * 0.5" class="small v-warn">You're hurt. Drinking a health potion first will improve your odds.</p>
    <div class="row">
      <button :class="['btn', found.odds.win < 35 ? 'btn-danger' : '']" :disabled="busy || !found.can_fight" @click="fight"><Icon name="sword" /> Fight <small>({{ found.energy.win }}–{{ found.energy.loss }} energy)</small></button>
      <button class="btn btn-ghost" :disabled="busy || (me?.energy ?? 0) < found.energy.flee" @click="flee">Flee <small>({{ found.energy.flee }} energy)</small></button>
      <RouterLink to="/inventory" class="btn btn-ghost btn-sm">Potions</RouterLink>
    </div>
    <p v-if="!found.can_fight" class="field-error">{{ found.reason }}</p>
  </div>

  <div v-if="last" :class="['card', 'fight', 'fight-' + last.outcome]">
    <EnemyCard :enemy="last.enemy">
      <div class="small">
        <b :class="{ win: last.outcome === 'win', loss: last.outcome === 'loss' }">{{ { win: 'Victory', loss: 'Defeat', draw: 'It escaped' }[last.outcome] }}</b>
        in {{ last.rounds }} {{ last.rounds === 1 ? 'round' : 'rounds' }}
        <template v-if="last.outcome === 'win'"> · <Icon name="silver" /> {{ n(last.rewards.silver) }} · <Icon name="xp" /> {{ n(last.rewards.xp) }} xp</template>
      </div>
    </EnemyCard>
    <BattleLog :events="last.log" />
  </div>
</template>
