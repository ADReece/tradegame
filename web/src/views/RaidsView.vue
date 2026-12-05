<script setup lang="ts">
import { RouterLink } from 'vue-router'
import Icon from '../components/Icon.vue'
import ItemTag from '../components/ItemTag.vue'
import RaidBossCard from '../components/RaidBossCard.vue'
import RaidResults from '../components/RaidResults.vue'
import { useRaids } from '../raids'
import { clock, timeUntil } from '../format'

// Raid events for your tier only; the world boss roams the Hunt page.
const { data, now, load } = useRaids()
</script>

<template>
  <div class="card-head"><h1>Raids</h1><span class="pill">{{ data?.energy_cost ?? 25 }} energy per strike</span></div>
  <div class="card raid-schedule">
    <div>
      <div class="muted small">Your raid · levels {{ data?.tier.min }}–{{ data?.tier.max }}</div>
      <div><b>{{ data?.tier.name ?? '…' }}</b> <span class="muted small">· {{ data?.tier.bosses.daily }} bosses daily, {{ data?.tier.bosses.weekly }} in the weekly raid</span></div>
      <div class="muted small">Daily 12:00 and 20:00 · Weekly Saturday 21:00 (UK time)</div>
    </div>
    <div v-if="data?.next" class="raid-next"><div class="muted small">Next: {{ data.next.label }}</div><div><b>{{ clock(data.next.starts_at) }}</b> <span class="muted">in {{ timeUntil(data.next.starts_at, now) }}</span></div></div>
  </div>
  <template v-if="data">
    <RaidResults v-if="data.last?.my_hits && data.last.ended_at && now - new Date(data.last.ended_at).getTime() < 86_400_000" :raid="data.last" />
    <RaidBossCard v-for="r in data.events" :key="r.id" :raid="r" :energy-cost="data.energy_cost" :now="now" @struck="load" />
    <div v-if="!data.events.length" class="card">
      <p class="muted" style="margin: 0">No raid is running for your level right now. Raids open at the times above: {{ data.tier.bosses.daily }} bosses to bring down, one after another, in 90 minutes (the weekly raid: {{ data.tier.bosses.weekly }} tougher bosses in three hours).</p>
      <p v-if="data.last" class="muted small">The last {{ data.last.label.toLowerCase() }} {{ data.last.status === 'slain' ? 'was cleared' + (data.last.leaderboard[0] ? '. Top damage: ' + data.last.leaderboard[0].name : '') : `ended with ${data.last.stage - 1} of ${data.last.stage_count} bosses down` }}.</p>
      <p v-if="data.world" class="small" style="margin-bottom: 0"><Icon name="boss" /> The world boss, {{ data.world.boss.name }}, is roaming. <RouterLink to="/hunt#world-boss">Fight it on the Hunt page</RouterLink>.</p>
    </div>

    <div class="card raid-loot">
      <h2>{{ data.tier.name }} loot</h2>
      <p class="small muted">Every boss pays silver and experience as it falls, shared by damage. Clear the whole raid and the top raiders win caches and keys, and everyone who dealt at least {{ data.tier.loot.epic_min_share_pct }}% of the damage takes home one of these Epics:</p>
      <div class="raid-loot-list"><ItemTag v-for="i in data.tier.loot.epics" :key="i.id" :item="i" /></div>
      <p class="small muted">Each of those Epics has a {{ data.tier.loot.legendary_pct }}% chance of being the raid's Legendary instead:</p>
      <div class="raid-loot-list"><ItemTag v-for="i in data.tier.loot.legendary" :key="i.id" :item="i" /></div>
      <h3>Weekly raid only</h3>
      <p class="small muted">On a weekly clear that chance rises to {{ data.tier.loot.weekly_legendary_pct }}%, and the Legendary can also be one of these, found nowhere else:</p>
      <div class="raid-loot-list"><ItemTag v-for="i in data.tier.loot.weekly" :key="i.id" :item="i" /></div>
    </div>
  </template>
</template>
