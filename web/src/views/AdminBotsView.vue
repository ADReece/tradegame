<script setup lang="ts">
// What the bots have been doing: actions per turn, what the game refused, and how they interact with players.
import { computed, onMounted, ref, watch } from 'vue'
import AdminNav from '../components/AdminNav.vue'
import TrendChart from '../components/TrendChart.vue'
import { get } from '../api/client'
import { n, timeAgo } from '../format'

interface Data {
  hours: number
  bots: { n: number; lo: number; hi: number; silver: number; gold: number }
  turns: number
  idle_turns: number
  actions: { action: string; count: number }[]
  skipped: { reason: string; count: number }[]
  hourly: Record<string, number>
  pvp: { bots_on_humans: number; bots_on_humans_won: number; humans_on_bots: number; humans_on_bots_won: number; bots_on_bots: number }
  helped_humans: number
  recent: { at: string; name: string; level: number; actions: string[]; skipped: string[] }[]
}
const data = ref<Data | null>(null)
const hours = ref(24)
const load = async () => (data.value = await get<Data>('/admin/insights/bots', { hours: hours.value }))
watch(hours, load)
onMounted(load)
const maxAction = computed(() => Math.max(1, ...(data.value?.actions ?? []).map((a) => a.count)))
const hourly = computed(() => Object.entries(data.value?.hourly ?? {}))
</script>

<template>
  <AdminNav />
  <template v-if="data">
    <div class="card">
      <div class="admin-filters"><label>Period <select v-model.number="hours"><option :value="1">Last hour</option><option :value="6">Last 6 hours</option><option :value="24">Last 24 hours</option><option :value="168">Last 7 days</option></select></label></div>
      <div class="stat-grid">
        <div class="stat"><div class="k">Bots</div><div class="v">{{ data.bots.n }}</div><div class="small muted">levels {{ data.bots.lo }}–{{ data.bots.hi }}</div></div>
        <div class="stat"><div class="k">Turns</div><div class="v">{{ n(data.turns) }}</div><div class="small muted">{{ data.idle_turns }} did nothing</div></div>
        <div class="stat"><div class="k">Helped players</div><div class="v">{{ data.helped_humans }}</div><div class="small muted">joined a player's fight</div></div>
        <div class="stat"><div class="k">Bot wealth</div><div class="v">{{ n(data.bots.silver) }}</div><div class="small muted">silver · {{ n(data.bots.gold) }} gold</div></div>
      </div>
      <p v-if="!data.turns" class="small muted">Bot turns are recorded from this update on.</p>
    </div>

    <div v-if="hourly.length" class="card">
      <h2>Turns per hour</h2>
      <TrendChart :labels="hourly.map(([h]) => new Date(h).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' }))" :series="[{ name: 'Bot turns', values: hourly.map(([, c]) => c), color: '#6aa9ff' }]" :height="120" />
    </div>

    <div class="card">
      <h2>What they did</h2>
      <p v-if="!data.actions.length" class="muted small">Nothing recorded in this period.</p>
      <div v-for="a in data.actions" :key="a.action" class="admin-action-row">
        <span>{{ a.action }}</span>
        <span class="admin-bar wide"><i :style="{ width: (100 * a.count) / maxAction + '%' }" /></span>
        <b class="num">{{ n(a.count) }}</b>
      </div>
    </div>

    <div class="card">
      <h2>Bots and players in PvP</h2>
      <table class="data">
        <tbody>
          <tr><td>Bots attacking players</td><td class="num">{{ data.pvp.bots_on_humans }}</td><td class="muted">bots won {{ data.pvp.bots_on_humans_won }}</td></tr>
          <tr><td>Players attacking bots</td><td class="num">{{ data.pvp.humans_on_bots }}</td><td class="muted">players won {{ data.pvp.humans_on_bots_won }}</td></tr>
          <tr><td>Bots attacking bots</td><td class="num">{{ data.pvp.bots_on_bots }}</td><td></td></tr>
        </tbody>
      </table>
    </div>

    <div v-if="data.skipped.length" class="card">
      <h2>What the game refused</h2>
      <p class="small muted">Steps a bot tried that the game said no to. A steady trickle is normal; a flood of one reason points at a bot bug.</p>
      <table class="data"><tbody><tr v-for="s in data.skipped" :key="s.reason"><td class="admin-wrap">{{ s.reason }}</td><td class="num">{{ n(s.count) }}</td></tr></tbody></table>
    </div>

    <div class="card">
      <h2>Latest turns</h2>
      <ul class="admin-log">
        <li v-for="(t, i) in data.recent" :key="i"><span class="muted small">{{ timeAgo(t.at) }}</span> <b>{{ t.name }}</b> <span class="muted small">Lv {{ t.level }}</span>: {{ t.actions.length ? t.actions.join(', ') : 'nothing to do' }}<span v-if="t.skipped.length" class="muted small"> · refused: {{ t.skipped.join('; ') }}</span></li>
      </ul>
    </div>
  </template>
</template>
