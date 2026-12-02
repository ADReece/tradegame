<script setup lang="ts">
import { RouterLink } from 'vue-router'
import Icon from '../components/Icon.vue'
import RaidBossCard from '../components/RaidBossCard.vue'
import { useRaids } from '../raids'
import { clock, timeUntil } from '../format'

// Raid events only; the world boss roams the Hunt page.
const { data, now, load } = useRaids()
</script>

<template>
  <div class="card-head"><h1>Raids</h1><span class="pill">{{ data?.energy_cost ?? 25 }} energy per strike</span></div>
  <div class="card raid-schedule">
    <div><div class="muted small">Raid events (UK time)</div><div><b>Daily</b> 12:00 and 20:00 · <b>Weekly</b> Saturday 21:00</div></div>
    <div v-if="data?.next" class="raid-next"><div class="muted small">Next: {{ data.next.label }}</div><div><b>{{ clock(data.next.starts_at) }}</b> <span class="muted">in {{ timeUntil(data.next.starts_at, now) }}</span></div></div>
  </div>
  <template v-if="data">
    <RaidBossCard v-for="r in data.events" :key="r.id" :raid="r" :energy-cost="data.energy_cost" :now="now" @struck="load" />
    <div v-if="!data.events.length" class="card">
      <p class="muted" style="margin: 0">No raid is running right now. Raid bosses appear at the times above and stay for an hour (two on Saturdays).</p>
      <p v-if="data.last" class="muted small">The last {{ data.last.label.toLowerCase() }} ({{ data.last.boss.name }}) {{ data.last.status === 'slain' ? 'was slain' + (data.last.leaderboard[0] ? '. Top damage: ' + data.last.leaderboard[0].name : '') : 'escaped before it could be killed' }}.</p>
      <p v-if="data.world" class="small" style="margin-bottom: 0"><Icon name="boss" /> The world boss, {{ data.world.boss.name }}, is roaming. <RouterLink to="/hunt#world-boss">Fight it on the Hunt page</RouterLink>.</p>
    </div>
  </template>
</template>
