<script setup lang="ts">
// Crate pulls against their configured odds: by rarity, and item by item within each rarity.
import { onMounted, ref, watch } from 'vue'
import AdminNav from '../components/AdminNav.vue'
import { get } from '../api/client'
import { n, rarityClass, timeAgo } from '../format'

interface Rarity { rarity: number; rarity_name: string; expected_pct: number; count: number; actual_pct: number | null; expected_count: number; z: number | null; items: { name: string; count: number }[]; items_p: number | null; items_flag: boolean }
interface Crate { tier: number; crate: string; openings: number; rarities: Rarity[]; chi2: number; df: number; p: number | null; flag: boolean }
interface Data { crates: Crate[]; flag_p: number; pity_threshold: number; recent_big: { at: string; name: string; is_bot: boolean; item: string; rarity: number; crate: string }[] }

const data = ref<Data | null>(null)
const days = ref(0)
const who = ref<'all' | 'humans' | 'bots'>('all')
const open = ref<Record<string, boolean>>({})
const load = async () => (data.value = await get<Data>('/admin/insights/crates', { days: days.value, who: who.value }))
watch([days, who], load)
onMounted(load)

const pct = (p: number | null) => (p === null ? '—' : p < 0.001 ? '< 0.1%' : (p * 100).toFixed(p < 0.1 ? 1 : 0) + '%')
const verdict = (c: Crate) => c.p === null ? 'No pulls yet' : c.openings < 30 ? 'Too few pulls to judge' : c.flag ? 'Unlikely under the configured odds — worth a look' : 'Consistent with the configured odds'
const zClass = (z: number | null) => (z === null ? '' : Math.abs(z) >= 3 ? 'bad' : Math.abs(z) >= 2 ? 'warn' : '')
</script>

<template>
  <AdminNav />
  <div class="card">
    <div class="admin-filters">
      <label>Period <select v-model.number="days"><option :value="1">Last 24 hours</option><option :value="7">Last 7 days</option><option :value="30">Last 30 days</option><option :value="0">All time</option></select></label>
      <label>Who <select v-model="who"><option value="all">Everyone</option><option value="humans">Players</option><option value="bots">Bots</option></select></label>
    </div>
    <p class="small muted">
      <b>p</b> is the chance of a spread at least this uneven if the odds are right; below {{ pct(data?.flag_p ?? 0.01) }} is flagged.
      <b>z</b> is how many standard deviations a count is from expected (±2 is common by chance, ±3 rarely).
      Guaranteed pulls after {{ data?.pity_threshold ?? 40 }} dry openings count as normal pulls, so heavy openers can show slightly more Legendaries.
    </p>
  </div>

  <div v-for="c in data?.crates ?? []" :key="c.tier" :class="['card', { 'admin-flag': c.flag }]">
    <div class="card-head">
      <h2>{{ c.crate }}</h2>
      <span class="pill">{{ n(c.openings) }} opened</span>
    </div>
    <p :class="['small', c.flag ? 'bad' : 'muted']">{{ verdict(c) }}<template v-if="c.p !== null"> · p = {{ pct(c.p) }} (χ² {{ c.chi2 }}, {{ c.df }} df)</template></p>
    <div class="table-scroll">
      <table class="data">
        <thead><tr><th>Rarity</th><th class="num">Odds</th><th class="num">Actual</th><th class="num">Pulls</th><th class="num">Expected</th><th class="num">z</th><th>Items (even split?)</th></tr></thead>
        <tbody>
          <template v-for="r in c.rarities" :key="r.rarity">
            <tr>
              <td :class="['item', rarityClass(r.rarity)]">{{ r.rarity_name }}</td>
              <td class="num">{{ r.expected_pct }}%</td>
              <td class="num">{{ r.actual_pct === null ? '—' : r.actual_pct + '%' }}</td>
              <td class="num">{{ n(r.count) }}</td>
              <td class="num muted">{{ r.expected_count }}</td>
              <td :class="['num', zClass(r.z)]">{{ r.z ?? '—' }}</td>
              <td>
                <button type="button" class="linkish" @click="open[c.tier + '-' + r.rarity] = !open[c.tier + '-' + r.rarity]">{{ r.items.length }} items</button>
                <span v-if="r.items_p !== null" :class="['small', r.items_flag ? 'bad' : 'muted']"> · p = {{ pct(r.items_p) }}{{ r.items_flag ? ' ⚠' : '' }}</span>
              </td>
            </tr>
            <tr v-if="open[c.tier + '-' + r.rarity]" class="admin-sub">
              <td colspan="7"><span v-for="i in r.items" :key="i.name" class="admin-chip">{{ i.name }} <b>{{ i.count }}</b></span></td>
            </tr>
          </template>
        </tbody>
      </table>
    </div>
  </div>

  <div v-if="data" class="card">
    <h2>Latest Legendary and Mythic pulls</h2>
    <p v-if="!data.recent_big.length" class="muted small">None in this filter.</p>
    <table v-else class="data">
      <tbody><tr v-for="(r, i) in data.recent_big" :key="i"><td class="muted">{{ timeAgo(r.at) }}</td><td>{{ r.name }}<span v-if="r.is_bot" class="muted small"> bot</span></td><td :class="['item', rarityClass(r.rarity)]">{{ r.item }}</td><td class="muted">{{ r.crate }}</td></tr></tbody>
    </table>
  </div>
</template>
