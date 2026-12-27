<script setup lang="ts">
import { nextTick, onMounted, ref, watch } from 'vue'
import Icon from '../components/Icon.vue'
import Sigil from '../components/Sigil.vue'
import PlayerName from '../components/PlayerName.vue'
import EnergyPotions from '../components/EnergyPotions.vue'
import { get } from '../api/client'
import { usePlayers } from '../stores/players'
import { timeAgo, timeUntil } from '../format'
import type { Player } from '../api/types'

interface Attack { id: number; attacker: string; defender: string; you_attacked: boolean; outcome: 'won' | 'lost' | 'draw'; silver: number; rating_change: number; at: string; countered: boolean }
const players = usePlayers()
const tab = ref<'ranks' | 'log'>('ranks')
const list = ref<Player[]>([])
// Energy an attack costs (from the server).
const cost = ref(30)
const attacks = ref<Attack[]>([])

interface RankMeta { current_page: number; last_page: number; total: number; per_page: number; sort: 'level' | 'rating'; my_rank: number; my_page: number; level_range: { min: number; max: number } }
const sort = ref<'level' | 'rating'>('level')
const inRange = ref(false)
const meta = ref<RankMeta | null>(null)
const table = ref<HTMLElement | null>(null)

// Opens on your own page, so you see who's around you; page numbers after that.
async function load(page: number | 'me' = meta.value?.current_page ?? 'me') {
  const r = await get<{ players: Player[]; energy_cost?: number; meta: RankMeta }>('/players', { sort: sort.value, page, per_page: 25, in_range: inRange.value ? 1 : undefined })
  list.value = r.players
  meta.value = r.meta
  if (r.energy_cost) cost.value = r.energy_cost
  if (page === 'me') nextTick(() => table.value?.querySelector('.my-row')?.scrollIntoView({ block: 'nearest' }))
}
function sortBy(by: 'level' | 'rating') {
  sort.value = by
  load('me')
}
const near = (p: Player) => !!meta.value && p.level >= meta.value.level_range.min && p.level <= meta.value.level_range.max
watch(inRange, () => load('me'))
const loadLog = async () => (attacks.value = (await get<{ attacks: Attack[] }>('/attacks')).attacks)
onMounted(() => load('me'))
// Ratings change after an attack made from here or from a name menu anywhere.
watch(() => players.attacks, () => (tab.value === 'log' ? loadLog() : load()))
</script>

<template>
  <div class="card-head"><h1>Blood Ranks</h1><span class="pill" title="Attack anyone within 5 levels of you. Someone your level or lower gets 10 seconds to counter.">{{ cost }} energy per attack · your level or higher</span></div>
  <div class="tabs">
    <a href="#" :class="{ active: tab === 'ranks' }" @click.prevent="tab = 'ranks'"><Icon name="rating" /> Rankings</a>
    <a href="#" :class="{ active: tab === 'log' }" @click.prevent="tab = 'log'; loadLog()"><Icon name="skull" /> Attack log</a>
  </div>
  <div v-if="tab === 'ranks'" class="card table-wrap">
    <p class="muted small">Click a name to see their profile and gear.</p>
    <EnergyPotions :need="cost" label="Too tired to attack." @drank="load()" />
    <div class="ranks-tools">
      <span v-if="meta" class="muted small">You're <b>#{{ meta.my_rank }}</b> of {{ meta.total }} by {{ sort }}. Red rows are players you can attack now; grey ones are in range (level {{ meta.level_range.min }}–{{ meta.level_range.max }}) but can't be attacked yet.</span>
      <span class="grow"></span>
      <label class="small"><input v-model="inRange" type="checkbox" /> Only in range</label>
      <button class="btn btn-ghost btn-sm" type="button" :disabled="meta?.current_page === meta?.my_page" @click="load('me')">Find me</button>
    </div>
    <table ref="table" class="data">
      <tr>
        <th>#</th><th>Player</th>
        <th :class="['num', 'sortable', { sorted: sort === 'level' }]" :aria-sort="sort === 'level' ? 'descending' : 'none'"><button type="button" title="Sort by level" @click="sortBy('level')">Level{{ sort === 'level' ? ' ▾' : '' }}</button></th>
        <th :class="['num', 'sortable', { sorted: sort === 'rating' }]" :aria-sort="sort === 'rating' ? 'descending' : 'none'"><button type="button" title="Sort by rating" @click="sortBy('rating')">Rating{{ sort === 'rating' ? ' ▾' : '' }}</button></th>
        <th></th>
      </tr>
      <tr v-for="p in list" :key="p.id" :class="{ 'my-row': p.is_me, 'in-range': !p.is_me && near(p), blocked: !p.is_me && near(p) && !p.can_attack }">
        <td class="muted">{{ p.rank }}</td>
        <td><Sigil :name="p.name" /> <PlayerName :name="p.name" :is-bot="p.is_bot" /> <span v-if="p.is_me" class="muted small">(you)</span> <span v-if="p.is_bot" class="pill">bot</span> <span v-if="p.on_expedition" class="pill" title="Away on an expedition: can't be attacked"><Icon name="compass" /></span> <span v-if="p.shielded" class="pill" :title="'Shielded for ' + timeUntil(p.shield_until)"><Icon name="shield" /></span></td>
        <td class="num">{{ p.level }}</td><td class="num">{{ p.rating }}</td>
        <td><button v-if="!p.is_me" class="btn btn-danger btn-sm" :disabled="!p.can_attack" :title="p.reason ?? ''" @click="players.previewAttack(p.name)">Attack</button></td>
      </tr>
    </table>
    <nav v-if="meta && meta.last_page > 1" class="pager">
      <button class="btn btn-ghost btn-sm" :disabled="meta.current_page <= 1" @click="load(1)">First</button>
      <button class="btn btn-ghost btn-sm" :disabled="meta.current_page <= 1" @click="load(meta.current_page - 1)">Previous</button>
      <span class="muted small">Page {{ meta.current_page }} of {{ meta.last_page }}</span>
      <button class="btn btn-ghost btn-sm" :disabled="meta.current_page >= meta.last_page" @click="load(meta.current_page + 1)">Next</button>
      <button class="btn btn-ghost btn-sm" :disabled="meta.current_page >= meta.last_page" @click="load(meta.last_page)">Last</button>
    </nav>
  </div>
  <div v-else class="card table-wrap">
    <p v-if="!attacks.length" class="muted">No fights yet.</p>
    <table v-else class="data">
      <tr v-for="a in attacks" :key="a.id">
        <td v-if="a.you_attacked">You attacked <PlayerName :name="a.defender" />{{ a.countered ? ' (they countered)' : '' }}</td>
        <td v-else><PlayerName :name="a.attacker" /> attacked you{{ a.countered ? ' (you countered)' : '' }}</td>
        <td><b :class="{ win: a.outcome === 'won', loss: a.outcome === 'lost' }">{{ a.outcome }}</b></td>
        <td class="num"><Icon name="silver" /> {{ a.outcome === 'lost' ? '-' : '+' }}{{ a.silver }}</td>
        <td class="num">{{ a.rating_change > 0 ? '+' : '' }}{{ a.rating_change }}</td>
        <td class="muted small">{{ timeAgo(a.at) }}</td>
      </tr>
    </table>
  </div>
</template>
