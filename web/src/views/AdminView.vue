<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import AdminNav from '../components/AdminNav.vue'
import Icon from '../components/Icon.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { useFlash } from '../stores/flash'
import { askConfirm } from '../confirm'
import { n } from '../format'
import type { ActionResult } from '../api/types'

interface Player { name: string; level: number; hp: number; max_hp: number; energy: number; max_energy: number; silver: number; gold: number; is_bot: boolean; is_admin: boolean }
interface Giftable { key: string; name: string; kind: 'currency' | 'key' | 'crate' | 'potion' }
interface LogRow { id: number; admin: string; target: string | null; action: string; details: { characters?: number; highest_level?: number; what?: string; amount?: number; minutes?: number; reason?: string | null; removed?: number; text?: string } | null; at: string }
interface AdminData { players: Player[]; giftables: Giftable[]; limits: Record<string, number>; log: LogRow[] }

const flash = useFlash()
const { busy, run } = useAction()
const data = ref<AdminData | null>(null)
const muted = ref<{ name: string; until: string; reason: string | null }[]>([])
const player = ref('')
const what = ref('gold')
const amount = ref(100)
const showBots = ref(false)
const wipeWord = ref('')

const players = computed(() => data.value?.players.filter((p) => showBots.value || !p.is_bot) ?? [])
const selected = computed(() => data.value?.players.find((p) => p.name === player.value) ?? null)
const groups = computed(() => {
  const g: Record<string, Giftable[]> = { Currency: [], Keys: [], Crates: [], Potions: [] }
  const label = { currency: 'Currency', key: 'Keys', crate: 'Crates', potion: 'Potions' } as const
  for (const x of data.value?.giftables ?? []) g[label[x.kind]].push(x)
  return Object.entries(g).filter(([, v]) => v.length)
})
const limit = computed(() => data.value?.limits[what.value === 'silver' || what.value === 'gold' ? what.value : 'item'] ?? 1)
const giftName = (key?: string) => data.value?.giftables.find((g) => g.key === key)?.name ?? key
const mins = (m: number) => (m >= 1440 ? `${m / 1440}d` : m >= 60 ? `${m / 60}h` : `${m}m`)
const describe = (r: LogRow) => r.action === 'give' ? `gave ${n(r.details?.amount ?? 0)} × ${giftName(r.details?.what)} to ${r.target}` : r.action === 'heal' ? `healed ${r.target}` : r.action === 'kill' ? `struck down ${r.target}`
  : r.action === 'chat_mute' ? `muted ${r.target} for ${mins(r.details?.minutes ?? 0)}${r.details?.reason ? ` (${r.details.reason})` : ''}${r.details?.removed ? `, removed ${r.details.removed} messages` : ''}`
  : r.action === 'chat_unmute' ? `unmuted ${r.target}`
  : r.action === 'wipe' ? `wiped the game: ${n(r.details?.characters ?? 0)} characters reset to level 1`
  : r.action === 'chat_delete' ? `deleted ${r.target ? `${r.target}'s` : 'a'} message “${r.details?.text ?? ''}”` : `${r.action} ${r.target ?? ''}`
const when = (iso: string) => new Date(iso).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })

async function load() {
  ;[data.value, muted.value] = await Promise.all([get<AdminData>('/admin'), get<{ muted: typeof muted.value }>('/admin/chat').then((r) => r.muted)])
  if (!player.value && players.value.length) player.value = players.value[0].name
}
async function act(path: 'heal' | 'kill' | 'give') {
  const target = player.value
  if (!target) return
  if (path === 'kill' && !(await askConfirm({ title: `Strike down ${target}?`, body: 'Their health drops to 0.', action: 'Strike down', danger: true }))) return
  const body = path === 'give' ? { player: target, what: what.value, amount: amount.value } : { player: target }
  const r = await run(() => post<ActionResult & { message: string }>(`/admin/${path}`, body))
  if (r) {
    flash.show('success', r.message)
    await load()
  }
}
async function unmute(name: string) {
  const r = await run(() => post<{ message: string }>('/admin/chat/unmute', { player: name }))
  if (r) {
    flash.show('success', r.message)
    await load()
  }
}
async function wipe() {
  const yes = await askConfirm({
    title: 'Wipe the game?',
    body: 'Every character, bots included, goes back to level 1 with the starter kit.',
    warning: 'All items, pets, silver, gold, auctions, trades, exchange orders, parties and raids are deleted. This cannot be undone.',
    action: 'Wipe everything',
    danger: true,
  })
  if (!yes) return
  const r = await run(() => post<{ message: string }>('/admin/wipe', { confirm: wipeWord.value }))
  if (r) {
    flash.show('success', r.message)
    window.location.reload()
  }
}
onMounted(load)
</script>

<template>
  <AdminNav />
  <p class="muted">Heal, strike down or give to any player. They get a private message saying what happened, and every action is logged below. Gifted items are bound, so they can't be sold on.</p>

  <div v-if="data" class="card">
    <div class="field">
      <label for="admin-player">Player</label>
      <select id="admin-player" v-model="player">
        <option v-for="p in players" :key="p.name" :value="p.name">{{ p.name }} · Lv {{ p.level }}{{ p.is_bot ? ' (bot)' : '' }}{{ p.is_admin ? ' ★' : '' }}</option>
      </select>
      <label class="small muted"><input v-model="showBots" type="checkbox" /> Include bots</label>
    </div>
    <div v-if="selected" class="stat-grid admin-stats">
      <div class="stat"><div class="k"><Icon name="hp" /> Health</div><div class="v">{{ n(selected.hp) }} <small>/ {{ n(selected.max_hp) }}</small></div></div>
      <div class="stat"><div class="k"><Icon name="energy" /> Energy</div><div class="v">{{ n(selected.energy) }} <small>/ {{ n(selected.max_energy) }}</small></div></div>
      <div class="stat"><div class="k"><Icon name="silver" /> Silver</div><div class="v">{{ n(selected.silver) }}</div></div>
      <div class="stat"><div class="k"><Icon name="gold" /> Gold</div><div class="v">{{ n(selected.gold) }}</div></div>
    </div>
    <div class="admin-actions">
      <button class="btn" :disabled="busy || !player" @click="act('heal')"><Icon name="hp" /> Full heal</button>
      <button class="btn btn-danger" :disabled="busy || !player" @click="act('kill')"><Icon name="skull" /> Kill</button>
    </div>
  </div>

  <div v-if="data" class="card">
    <h2>Give</h2>
    <div class="admin-give">
      <div class="field">
        <label for="admin-what">What</label>
        <select id="admin-what" v-model="what">
          <optgroup v-for="[label, items] in groups" :key="label" :label="label">
            <option v-for="g in items" :key="g.key" :value="g.key">{{ g.name }}</option>
          </optgroup>
        </select>
      </div>
      <div class="field">
        <label for="admin-amount">Amount</label>
        <input id="admin-amount" v-model.number="amount" type="number" min="1" :max="limit" />
      </div>
      <button class="btn" :disabled="busy || !player || amount < 1 || amount > limit" @click="act('give')"><Icon name="bag" /> Give to {{ player || '…' }}</button>
    </div>
    <p class="small muted">Up to {{ n(limit) }} at a time.</p>
  </div>

  <div v-if="data" class="card">
    <h2>Muted in chat</h2>
    <p v-if="!muted.length" class="muted small">Nobody is muted. Mute players from the ⋯ menu on their chat messages.</p>
    <ul class="admin-log">
      <li v-for="m in muted" :key="m.name"><b>{{ m.name }}</b> until {{ when(m.until) }}<span v-if="m.reason" class="muted"> · {{ m.reason }}</span> <button class="btn btn-sm" :disabled="busy" @click="unmute(m.name)">Unmute</button></li>
    </ul>
  </div>

  <div v-if="data" class="card admin-danger">
    <h2>Wipe the game</h2>
    <p class="small muted">Resets every character to level 1 with the starter kit and deletes all items, currency, auctions, trades, exchange orders, parties and raids. Accounts, chat and balance settings are kept.</p>
    <div class="admin-actions">
      <input v-model="wipeWord" aria-label="Type WIPE to confirm" placeholder="Type WIPE" autocomplete="off" />
      <button class="btn btn-danger" :disabled="busy || wipeWord !== 'WIPE'" @click="wipe"><Icon name="skull" /> Wipe everything</button>
    </div>
  </div>

  <div v-if="data" class="card">
    <h2>Recent admin actions</h2>
    <p v-if="!data.log.length" class="muted small">Nothing yet.</p>
    <ul class="admin-log">
      <li v-for="r in data.log" :key="r.id"><span class="muted small">{{ when(r.at) }}</span> <b>{{ r.admin }}</b> {{ describe(r) }}</li>
    </ul>
  </div>
</template>
