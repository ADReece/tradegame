<script setup lang="ts">
// Attacks on you: while one is coming in you get a few seconds and a Counter
// button; afterwards, how it went. Arrives live over websockets; polls when
// they're off.
import { computed, onMounted, onUnmounted, ref } from 'vue'
import Icon from './Icon.vue'
import { get, post } from '../api/client'
import { realtime } from '../realtime'
import { useAction } from '../action'
import { usePlayers, type FightResult, type PendingAttack } from '../stores/players'
import { useSession } from '../stores/session'
import { n } from '../format'

interface Attacked { id: number; attacker: string; attacker_level: number; outcome: 'won' | 'lost' | 'draw'; silver: number; rating_change: number; countered: boolean; pending_id: number | null; at: string }

const session = useSession()
const players = usePlayers()
const { busy, run } = useAction()
const incoming = ref<PendingAttack[]>([])
const alerts = ref<Attacked[]>([])
const dismissed = new Set<number>()
// Attacks you countered: you saw the fight, so no result alert for them.
const countered = new Set<number>()
const now = ref(Date.now())
let tick: number | undefined
let poll: number | undefined

function addIncoming(list: PendingAttack[]) {
  for (const p of list) if (!incoming.value.some((x) => x.id === p.id)) incoming.value.unshift(p)
}
function dropIncoming(id: number) {
  incoming.value = incoming.value.filter((p) => p.id !== id)
}
function addResult(a: Attacked) {
  if (a.pending_id) dropIncoming(a.pending_id)
  if ((a.pending_id && countered.has(a.pending_id)) || dismissed.has(a.id) || alerts.value.some((x) => x.id === a.id)) return
  alerts.value.unshift(a)
}
async function load() {
  try {
    addIncoming((await get<{ attacks: PendingAttack[] }>('/attacks/incoming')).attacks)
  } catch { /* alerts are a nicety */ }
}
function dismiss(id: number) {
  dismissed.add(id)
  alerts.value = alerts.value.filter((a) => a.id !== id)
}
async function counter(p: PendingAttack) {
  countered.add(p.id)
  const r = await run(() => post<FightResult>(`/attacks/${p.id}/counter`))
  dropIncoming(p.id)
  if (r) players.showResult(r)
  else countered.delete(p.id) // too late: the result alert will say how it went
}
const left = (p: PendingAttack) => Math.max(0, Math.ceil((new Date(p.resolves_at).getTime() - now.value) / 1000))
const live = computed(() => incoming.value.filter((p) => left(p) > 0))
// Results fade after a minute; the chat keeps a record.
const shown = computed(() => alerts.value.filter((a) => now.value - new Date(a.at).getTime() < 60_000).slice(0, 3))

onMounted(() => {
  load()
  tick = window.setInterval(() => (now.value = Date.now()), 250)
  const echo = realtime()
  if (echo && session.user) {
    echo.private(`users.${session.user.id}`)
      .listen('.pvp.incoming', (p: PendingAttack) => addIncoming([p]))
      .listen('.pvp.settled', (e: { id: number }) => dropIncoming(e.id))
      .listen('.pvp.attacked', (a: Attacked) => {
        addResult(a)
        session.refresh().catch(() => {})
        players.attacks++
      })
  } else {
    poll = window.setInterval(load, 3_000)
  }
})
onUnmounted(() => {
  clearInterval(tick)
  clearInterval(poll)
})
</script>

<template>
  <div v-if="live.length || shown.length" class="attack-alerts" role="region" aria-label="Attacks on you">
    <div v-for="p in live" :key="'in' + p.id" class="card attack-alert aa-incoming" role="alert">
      <div class="aa-head"><Icon name="skull" /> <b>{{ p.attacker }}</b>&nbsp;(level {{ p.attacker_level }}) is attacking you!</div>
      <div class="row" style="margin-top: 6px">
        <button class="btn btn-danger btn-sm" :disabled="busy" @click="counter(p)"><Icon name="sword" /> Counter ({{ left(p) }}s)</button>
        <span class="muted small">+{{ p.counter_atk_pct }}% attack, and no defending bonus for them</span>
      </div>
    </div>
    <div v-for="a in shown" :key="a.id" :class="['card', 'attack-alert', 'aa-' + a.outcome]" role="alert">
      <div class="aa-head">
        <Icon name="skull" />
        <b>{{ a.attacker }}</b>&nbsp;attacked you{{ a.countered ? ' and you countered' : '' }}
        <button class="chat-close" aria-label="Dismiss" @click="dismiss(a.id)">×</button>
      </div>
      <p class="small" style="margin: 4px 0">
        <template v-if="a.outcome === 'won'">You won: <b class="win"><Icon name="silver" /> +{{ n(a.silver) }}</b> · <b class="win">+{{ a.rating_change }} rating</b></template>
        <template v-else-if="a.outcome === 'lost'">They won: <b class="loss"><Icon name="silver" /> -{{ n(a.silver) }}</b> · <b class="loss">{{ a.rating_change }} rating</b></template>
        <template v-else>A draw. Nothing changed hands.</template>
      </p>
    </div>
  </div>
</template>
