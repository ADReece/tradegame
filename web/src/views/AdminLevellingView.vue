<script setup lang="ts">
// How fast players are levelling: XP per day, each player's pace, and the level spread.
import { computed, onMounted, ref } from 'vue'
import AdminNav from '../components/AdminNav.vue'
import TrendChart from '../components/TrendChart.vue'
import { get } from '../api/client'
import { n, timeAgo } from '../format'

interface Data {
  players: { name: string; level: number; exp: number; next: number; xp_today: number; xp_7d: number; days_to_level: number | null; energy: number; max_energy: number; rating: number; last_seen: string | null }[]
  levels: { level: number; humans: number; bots: number }[]
  daily: { day: string; humans: number; bots: number }[]
  curve: { level: number; xp: number }[]
}
const data = ref<Data | null>(null)
onMounted(async () => (data.value = await get<Data>('/admin/insights/levelling')))
const maxLevelCount = computed(() => Math.max(1, ...(data.value?.levels ?? []).map((l) => l.humans + l.bots)))
</script>

<template>
  <AdminNav />
  <template v-if="data">
    <div class="card">
      <h2>Experience gained per day</h2>
      <TrendChart :labels="data.daily.map((d) => d.day.slice(5))" :series="[{ name: 'Players', values: data.daily.map((d) => d.humans), color: '#ff9f1c' }, { name: 'Bots', values: data.daily.map((d) => d.bots), color: '#6aa9ff' }]" />
    </div>

    <div class="card">
      <h2>Players</h2>
      <p class="small muted">Days to next level uses each player's average over the last 7 days.</p>
      <div class="table-scroll">
        <table class="data">
          <thead><tr><th>Player</th><th class="num">Level</th><th>Progress</th><th class="num">XP today</th><th class="num">XP 7 days</th><th class="num">Days to level</th><th class="num">Energy</th><th>Seen</th></tr></thead>
          <tbody>
            <tr v-for="p in data.players" :key="p.name">
              <td>{{ p.name }}</td>
              <td class="num">{{ p.level }}</td>
              <td><span class="admin-bar"><i :style="{ width: Math.min(100, (100 * p.exp) / Math.max(1, p.next)) + '%' }" /></span> <span class="small muted">{{ n(p.exp) }} / {{ n(p.next) }}</span></td>
              <td class="num">{{ n(p.xp_today) }}</td>
              <td class="num">{{ n(p.xp_7d) }}</td>
              <td class="num">{{ p.days_to_level ?? '—' }}</td>
              <td class="num">{{ p.energy }} / {{ p.max_energy }}</td>
              <td class="muted">{{ p.last_seen ? timeAgo(p.last_seen) : 'never' }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <div class="card">
      <h2>Level spread</h2>
      <p class="small muted"><i class="admin-key" style="background: #ff9f1c" /> players · <i class="admin-key" style="background: #6aa9ff" /> bots</p>
      <div class="admin-levels">
        <div v-for="l in data.levels" :key="l.level" class="admin-level" :title="`Level ${l.level}: ${l.humans} players, ${l.bots} bots`">
          <span class="small muted">{{ l.level }}</span>
          <span class="admin-level-bar"><i class="h" :style="{ width: (100 * l.humans) / maxLevelCount + '%' }" /><i class="b" :style="{ width: (100 * l.bots) / maxLevelCount + '%' }" /></span>
          <span class="small">{{ l.humans || '' }}<span class="muted">{{ l.bots ? (l.humans ? ' + ' : '') + l.bots : '' }}</span></span>
        </div>
      </div>
    </div>

    <div class="card">
      <h2>XP needed per level</h2>
      <table class="data"><tbody><tr v-for="c in data.curve" :key="c.level"><td>Level {{ c.level }} → {{ c.level + 1 }}</td><td class="num">{{ n(c.xp) }}</td></tr></tbody></table>
    </div>
  </template>
</template>
