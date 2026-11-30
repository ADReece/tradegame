<script setup lang="ts">
import { onMounted, ref } from 'vue'
import Icon from '../components/Icon.vue'
import Sigil from '../components/Sigil.vue'
import BattleLog from '../components/BattleLog.vue'
import AttackPreview from '../components/AttackPreview.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { timeAgo, timeUntil } from '../format'
import type { ActionResult, LogEvent, Player } from '../api/types'

interface Attack { id: number; attacker: string; defender: string; you_attacked: boolean; outcome: 'won' | 'lost' | 'draw'; silver: number; rating_change: number; at: string }
const { busy, run } = useAction()
const tab = ref<'ranks' | 'log'>('ranks')
const players = ref<Player[]>([])
const attacks = ref<Attack[]>([])
const log = ref<LogEvent[]>([])
const previewing = ref<string | null>(null)

const load = async () => (players.value = (await get<{ players: Player[] }>('/players')).players)
const loadLog = async () => (attacks.value = (await get<{ attacks: Attack[] }>('/attacks')).attacks)
onMounted(load)

async function attack(name: string) {
  const r = await run(() => post<ActionResult>(`/players/${encodeURIComponent(name)}/attack`))
  previewing.value = null
  if (r) { log.value = r.log; load() }
}
</script>

<template>
  <div class="card-head"><h1>Blood Ranks</h1><span class="pill">30 energy per attack · ±5 levels</span></div>
  <div class="tabs">
    <a href="#" :class="{ active: tab === 'ranks' }" @click.prevent="tab = 'ranks'"><Icon name="rating" /> Rankings</a>
    <a href="#" :class="{ active: tab === 'log' }" @click.prevent="tab = 'log'; loadLog()"><Icon name="skull" /> Attack log</a>
  </div>
  <BattleLog :events="log" />
  <AttackPreview v-if="previewing" :name="previewing" :busy="busy" @attack="attack(previewing!)" @close="previewing = null" />
  <div v-if="tab === 'ranks'" class="card table-wrap">
    <table class="data">
      <tr><th>#</th><th>Player</th><th class="num">Level</th><th class="num">Rating</th><th></th></tr>
      <tr v-for="(p, i) in players" :key="p.id" :class="{ 'my-row': p.is_me }">
        <td class="muted">{{ i + 1 }}</td>
        <td><Sigil :name="p.name" /> {{ p.name }} <span v-if="p.is_bot" class="pill">bot</span> <span v-if="p.shielded" class="pill" :title="'Shielded for ' + timeUntil(p.shield_until)"><Icon name="shield" /></span></td>
        <td class="num">{{ p.level }}</td><td class="num">{{ p.rating }}</td>
        <td><button v-if="!p.is_me" class="btn btn-danger btn-sm" :disabled="busy || !p.can_attack" :title="p.reason ?? ''" @click="previewing = p.name">Attack</button></td>
      </tr>
    </table>
  </div>
  <div v-else class="card table-wrap">
    <p v-if="!attacks.length" class="muted">No fights yet.</p>
    <table v-else class="data">
      <tr v-for="a in attacks" :key="a.id">
        <td>{{ a.you_attacked ? `You attacked ${a.defender}` : `${a.attacker} attacked you` }}</td>
        <td><b :class="{ win: a.outcome === 'won', loss: a.outcome === 'lost' }">{{ a.outcome }}</b></td>
        <td class="num"><Icon name="silver" /> {{ a.outcome === 'lost' ? '-' : '+' }}{{ a.silver }}</td>
        <td class="num">{{ a.rating_change > 0 ? '+' : '' }}{{ a.rating_change }}</td>
        <td class="muted small">{{ timeAgo(a.at) }}</td>
      </tr>
    </table>
  </div>
</template>
