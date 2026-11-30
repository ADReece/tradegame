<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue'
import PlayerName from '../components/PlayerName.vue'
import Icon from '../components/Icon.vue'
import EnemyCard from '../components/EnemyCard.vue'
import StatBar from '../components/StatBar.vue'
import BattleLog from '../components/BattleLog.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { realtime } from '../realtime'
import { useSession } from '../stores/session'
import { clock, n, timeUntil } from '../format'
import type { ActionResult, LogEvent, Raid } from '../api/types'

interface Overview { world: Raid | null; events: Raid[]; next: { kind: string; label: string; starts_at: string } | null; last: Raid | null; schedule: { timezone: string }; energy_cost: number }
const session = useSession()
const { busy, run } = useAction()
const data = ref<Overview | null>(null)
const log = ref<LogEvent[]>([])
const now = ref(Date.now())
let ticker: number | undefined
let poller: number | undefined

const load = async () => (data.value = await get<Overview>('/raids'))
async function strike(r: Raid) {
  const res = await run(() => post<ActionResult & { raid: Raid }>(`/raids/${r.id}/strike`))
  if (res) { log.value = res.log; load() }
}
function patch(e: { raidId: number; hp: number; status: string; participants: number }) {
  for (const r of [data.value?.world, ...(data.value?.events ?? [])]) if (r && r.id === e.raidId) Object.assign(r, { hp: e.hp, status: e.status, participants: e.participants })
  if (e.status !== 'active') load()
}
onMounted(() => {
  load()
  ticker = window.setInterval(() => (now.value = Date.now()), 1000)
  const echo = realtime()
  if (echo) echo.channel('raids').listen('.raid.updated', patch)
  else poller = window.setInterval(load, 10000) // no websockets: refresh boss health every 10s
})
onUnmounted(() => { clearInterval(ticker); clearInterval(poller); realtime()?.leave('raids') })
</script>

<template>
  <div class="card-head"><h1>Raids</h1><span class="pill">{{ data?.energy_cost ?? 25 }} energy per strike</span></div>
  <BattleLog :events="log" />
  <div class="card raid-schedule">
    <div><div class="muted small">Raid events (UK time)</div><div><b>Daily</b> 12:00 and 20:00 · <b>Weekly</b> Saturday 21:00</div></div>
    <div v-if="data?.next" class="raid-next"><div class="muted small">Next: {{ data.next.label }}</div><div><b>{{ clock(data.next.starts_at) }}</b> <span class="muted">in {{ timeUntil(data.next.starts_at, now) }}</span></div></div>
  </div>
  <template v-if="data">
    <div v-for="r in [...data.events, ...(data.world ? [data.world] : [])]" :key="r.id" :class="['card', 'raid-card', { 'raid-event': r.kind !== 'world', ['raid-' + r.kind]: true }]">
      <div class="card-head"><h2>{{ r.label }}</h2><span v-if="r.kind !== 'world'" class="live-pill">Live</span></div>
      <EnemyCard :enemy="r.boss"><div class="muted small">{{ r.kind === 'world' ? 'Ends' : 'Escapes' }} in {{ timeUntil(r.ends_at, now) }} · {{ r.participants }} {{ r.participants === 1 ? 'raider' : 'raiders' }}</div></EnemyCard>
      <StatBar :cur="r.hp" :max="r.max_hp" kind="boss" label="Boss health" />
      <div class="row" style="margin-top: 14px">
        <button class="btn btn-danger btn-lg" :disabled="busy || r.status !== 'active' || (session.character?.energy ?? 0) < data.energy_cost || (session.character?.hp ?? 0) <= 0" @click="strike(r)"><Icon name="boss" /> Strike</button>
        <span class="muted small">Three blows at 150% damage. The boss hits back once. {{ r.kind === 'world' ? 'Top damage wins a Gilded Cache.' : 'Kill it before it escapes: everyone who took part shares the rewards.' }}</span>
      </div>
      <div class="grid-2" style="margin-top: 14px">
        <div><h3>Your contribution</h3><div v-if="r.my_hits" style="font-size: 1.4rem; font-weight: 800">{{ n(r.my_damage) }} <small class="muted" style="font-size: .6em">damage in {{ r.my_hits }} {{ r.my_hits === 1 ? 'strike' : 'strikes' }}</small></div><p v-else class="muted">You have not struck this boss yet.</p></div>
        <div><h3>Leaderboard</h3><p v-if="!r.leaderboard.length" class="muted">Nobody has struck yet.</p>
          <table v-else class="data"><tr v-for="(b, i) in r.leaderboard" :key="i" :class="{ 'my-row': b.is_me }"><td class="muted">{{ i + 1 }}</td><td><PlayerName :name="b.name" /></td><td class="num">{{ n(b.damage) }}</td></tr></table></div>
      </div>
    </div>
    <div v-if="!data.events.length && data.last" class="card muted">The last {{ data.last.label.toLowerCase() }} ({{ data.last.boss.name }}) {{ data.last.status === 'slain' ? 'was slain' + (data.last.leaderboard[0] ? '. Top damage: ' + data.last.leaderboard[0].name : '') : 'escaped before it could be killed' }}.</div>
    <div v-if="!data.world" class="card muted">The world boss was driven off. A new one will appear within the hour.</div>
  </template>
</template>
