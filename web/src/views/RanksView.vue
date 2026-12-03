<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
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

async function load() {
  const r = await get<{ players: Player[]; energy_cost?: number }>('/players')
  list.value = r.players
  if (r.energy_cost) cost.value = r.energy_cost
}
const loadLog = async () => (attacks.value = (await get<{ attacks: Attack[] }>('/attacks')).attacks)
onMounted(load)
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
    <table class="data">
      <tr><th>#</th><th>Player</th><th class="num">Level</th><th class="num">Rating</th><th></th></tr>
      <tr v-for="(p, i) in list" :key="p.id" :class="{ 'my-row': p.is_me }">
        <td class="muted">{{ i + 1 }}</td>
        <td><Sigil :name="p.name" /> <PlayerName :name="p.name" :is-bot="p.is_bot" /> <span v-if="p.is_bot" class="pill">bot</span> <span v-if="p.shielded" class="pill" :title="'Shielded for ' + timeUntil(p.shield_until)"><Icon name="shield" /></span></td>
        <td class="num">{{ p.level }}</td><td class="num">{{ p.rating }}</td>
        <td><button v-if="!p.is_me" class="btn btn-danger btn-sm" :disabled="!p.can_attack" :title="p.reason ?? ''" @click="players.previewAttack(p.name)">Attack</button></td>
      </tr>
    </table>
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
