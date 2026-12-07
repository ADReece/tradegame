<script setup lang="ts">
// Summon the world boss, start a raid event now, or send a live boss away.
import { onMounted, ref } from 'vue'
import AdminNav from '../components/AdminNav.vue'
import RaidBossCard from '../components/RaidBossCard.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { useFlash } from '../stores/flash'
import { askConfirm } from '../confirm'
import { timeAgo } from '../format'

interface Data { live: any[]; recent: { id: number; kind: string; label: string; boss: string; status: string; raiders: number; ended_at: string | null }[]; events: { kind: string; label: string; minutes: number }[]; tiers?: { tier: number; name: string; min: number; max: number }[] }
const data = ref<Data | null>(null)
const flash = useFlash()
const { busy, run } = useAction()
const minutes = ref<Record<string, number>>({})
// Which tier to start a raid in: 0 means every tier with players.
const tier = ref(0)
const now = ref(Date.now())

async function load() {
  data.value = await get<Data>('/admin/raids')
  for (const e of data.value.events) minutes.value[e.kind] ??= e.minutes
}
const act = (path: string, body: object, done: string) => run(async () => {
  data.value = await post<Data>(path, body)
  flash.show('success', done)
  return {}
})
const worldUp = () => data.value?.live.find((r) => r.kind === 'world')
async function summon() {
  const up = worldUp()
  if (up && !(await askConfirm({ title: 'Summon a new world boss?', body: `${up.boss.name} is already roaming. It will be sent away and its raiders get no rewards.`, action: 'Replace boss', danger: true }))) return
  act('/admin/raids/world', { replace: !!up }, 'World boss summoned. It is announced in chat and on Discord.')
}
async function end(r: any) {
  if (!(await askConfirm({ title: `Send ${r.boss.name} away now?`, body: 'Raiders get no rewards.', action: 'Send away', danger: true }))) return
  act(`/admin/raids/${r.id}/end`, {}, `${r.boss.name} has left.`)
}
onMounted(load)
</script>

<template>
  <AdminNav />
  <div class="card">
    <h2>Start a boss</h2>
    <p class="small muted">New bosses are announced in world chat and posted to every Discord server that ran <code>/setup</code>.</p>
    <div class="admin-raid-actions">
      <div class="admin-raid-action">
        <b>World boss</b>
        <span class="small muted">Stays 3 days or until killed. {{ worldUp() ? 'One is up now: summoning replaces it.' : 'Skips the hour-long cooldown.' }}</span>
        <button class="btn" :disabled="busy || !data" @click="summon">{{ worldUp() ? 'Replace world boss' : 'Summon world boss' }}</button>
      </div>
      <div v-for="e in data?.events ?? []" :key="e.kind" class="admin-raid-action">
        <b>{{ e.label }}</b>
        <label class="small muted">Lasts <input v-model.number="minutes[e.kind]" type="number" min="5" max="720" class="admin-minutes" /> minutes</label>
        <label class="small muted">In <select v-model.number="tier"><option :value="0">every tier with players</option><option v-for="t in data?.tiers ?? []" :key="t.tier" :value="t.tier">{{ t.name }} (levels {{ t.min }}–{{ t.max }})</option></select></label>
        <button class="btn" :disabled="busy || data?.live.some((r) => r.kind === e.kind && (!tier || r.tier?.tier === tier))" @click="act('/admin/raids/event', { kind: e.kind, minutes: minutes[e.kind], tier: tier || null }, `${e.label} started.`)">Start now</button>
      </div>
    </div>
  </div>

  <h2 v-if="data?.live.length">Live now</h2>
  <div v-for="r in data?.live ?? []" :key="r.id" class="admin-live">
    <RaidBossCard :raid="r" :energy-cost="25" :now="now" />
    <button class="btn btn-danger btn-sm" :disabled="busy" @click="end(r)">Send {{ r.boss.name }} away</button>
  </div>

  <div v-if="data" class="card">
    <h2>Recent bosses</h2>
    <p v-if="!data.recent.length" class="muted small">None yet.</p>
    <table v-else class="data">
      <thead><tr><th>Boss</th><th>Kind</th><th>Result</th><th class="num">Raiders</th><th>Ended</th></tr></thead>
      <tbody>
        <tr v-for="r in data.recent" :key="r.id"><td>{{ r.boss }}</td><td>{{ r.label }}</td><td :class="r.status === 'slain' ? 'ok' : 'muted'">{{ r.status === 'slain' ? 'Slain' : 'Escaped' }}</td><td class="num">{{ r.raiders }}</td><td class="muted">{{ timeAgo(r.ended_at) }}</td></tr>
      </tbody>
    </table>
  </div>
</template>
