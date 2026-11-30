<script setup lang="ts">
// "You were attacked" alerts, with a Counter-attack button while the revenge
// window is open. Arrives live over websockets; polls when they're off.
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import Icon from './Icon.vue'
import { get } from '../api/client'
import { realtime } from '../realtime'
import { usePlayers } from '../stores/players'
import { useSession } from '../stores/session'
import { n } from '../format'

interface Attacked { id: number; attacker: string; attacker_level: number; outcome: 'won' | 'lost' | 'draw'; silver: number; rating_change: number; was_revenge: boolean; revenge_until: string | null; revenge_atk_pct: number; at: string }

const session = useSession()
const players = usePlayers()
const alerts = ref<Attacked[]>([])
const dismissed = new Set<number>()
const now = ref(Date.now())
let tick: number | undefined
let poll: number | undefined

function add(list: Attacked[]) {
  for (const a of list) {
    if (dismissed.has(a.id) || alerts.value.some((x) => x.id === a.id)) continue
    alerts.value.unshift(a)
  }
}
async function load() {
  try {
    add((await get<{ attacks: Attacked[] }>('/revenge')).attacks)
  } catch { /* alerts are a nicety */ }
}
function dismiss(id: number) {
  dismissed.add(id)
  alerts.value = alerts.value.filter((a) => a.id !== id)
}
function counter(a: Attacked) {
  dismiss(a.id)
  players.previewAttack(a.attacker)
}
const left = (a: Attacked) => Math.max(0, Math.floor((new Date(a.revenge_until ?? 0).getTime() - now.value) / 1000))
const clock = (s: number) => `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`
// Alerts without an open window fade after a minute; the chat keeps a record.
const shown = computed(() => alerts.value.filter((a) => left(a) > 0 || now.value - new Date(a.at).getTime() < 60_000).slice(0, 3))

// An attack you just made may have been your revenge: drop that alert.
watch(() => players.attacks, load)

onMounted(() => {
  load()
  tick = window.setInterval(() => (now.value = Date.now()), 1000)
  const echo = realtime()
  if (echo && session.user) {
    echo.private(`users.${session.user.id}`).listen('.pvp.attacked', (a: Attacked) => {
      add([a])
      session.refresh().catch(() => {})
      players.attacks++
    })
  } else {
    poll = window.setInterval(load, 20_000)
  }
})
onUnmounted(() => {
  clearInterval(tick)
  clearInterval(poll)
})
</script>

<template>
  <div v-if="shown.length" class="attack-alerts" role="region" aria-label="Attacks on you">
    <div v-for="a in shown" :key="a.id" :class="['card', 'attack-alert', 'aa-' + a.outcome]" role="alert">
      <div class="aa-head">
        <Icon name="skull" />
        <b>{{ a.attacker }}</b>&nbsp;{{ a.was_revenge ? 'took revenge on you' : 'attacked you' }}
        <button class="chat-close" aria-label="Dismiss" @click="dismiss(a.id)">×</button>
      </div>
      <p class="small" style="margin: 4px 0">
        <template v-if="a.outcome === 'won'">You beat them off: <b class="win"><Icon name="silver" /> +{{ n(a.silver) }}</b> · <b class="win">+{{ a.rating_change }} rating</b></template>
        <template v-else-if="a.outcome === 'lost'">They won: <b class="loss"><Icon name="silver" /> -{{ n(a.silver) }}</b> · <b class="loss">{{ a.rating_change }} rating</b></template>
        <template v-else>A draw. Nothing changed hands.</template>
      </p>
      <div v-if="left(a) > 0" class="row">
        <button class="btn btn-danger btn-sm" @click="counter(a)"><Icon name="sword" /> Counter-attack</button>
        <span class="muted small">+{{ a.revenge_atk_pct }}% attack, no defending bonus for them · {{ clock(left(a)) }} left</span>
      </div>
    </div>
  </div>
</template>
