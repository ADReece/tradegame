<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import Icon from '../components/Icon.vue'
import PlayerName from '../components/PlayerName.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { useFlash } from '../stores/flash'
import { useSession } from '../stores/session'
import { n, rarityClass, timeUntil } from '../format'
import type { ActionResult } from '../api/types'
import { BOT_INVITE_URL } from '../discord'

const session = useSession()
const flash = useFlash()
const { busy, run } = useAction()

interface Leader { name: string; level: number; value: number; is_me: boolean }
interface Pull { name: string; is_me: boolean; item: string; rarity: number; rarity_name: string; crate: string; at: string }
interface Board { day: string; resets_at: string; xp: Leader[]; rating: Leader[]; pulls: Pull[] }
const board = ref<Board | null>(null)
const now = ref(Date.now())
let timer: number | undefined
const loadBoard = async () => { try { board.value = await get<Board>('/leaderboard/daily') } catch { /* the board is a nicety */ } }
onMounted(() => {
  loadBoard()
  // Keep it fresh while the page is open.
  timer = window.setInterval(() => { now.value = Date.now(); if (!document.hidden) loadBoard() }, 60000)
})
onUnmounted(() => clearInterval(timer))

async function claim() {
  const r = await run(() => post<ActionResult & { reward: { gold: number; silver: number } }>('/character/daily'))
  if (r) flash.show('success', `Daily reward: ${r.reward.gold} gold and ${n(r.reward.silver)} silver.`)
}
</script>

<template>
  <div v-if="session.character" class="hero card">
    <h1>Welcome back, {{ session.character.name }}</h1>
    <div class="row">
      <button v-if="session.character.daily_available" class="btn" :disabled="busy" @click="claim"><Icon name="gold" /> Claim daily reward</button>
      <RouterLink to="/hunt" class="btn btn-ghost"><Icon name="sword" /> Go hunting</RouterLink>
      <RouterLink :to="{ path: '/character', query: { tab: 'crates' }, hash: '#bags' }" class="btn btn-ghost"><Icon name="crate" /> Open crates</RouterLink>
      <a class="btn btn-discord" :href="BOT_INVITE_URL" target="_blank" rel="noopener">Add the bot to your Discord</a>
    </div>
  </div>
  <div v-if="board" class="card daily-board">
    <div class="card-head"><h2>Today's leaders</h2><span class="muted small">Resets in {{ timeUntil(board.resets_at, now) }} (midnight UTC)</span></div>
    <div class="board-cols">
      <div>
        <h3><Icon name="xp" /> Experience gained</h3>
        <p v-if="!board.xp.length" class="muted small">Nobody has earned any experience yet today.</p>
        <table v-else class="data"><tr v-for="(r, i) in board.xp" :key="r.name" :class="{ 'my-row': r.is_me }"><td class="muted">{{ i + 1 }}</td><td><PlayerName :name="r.name" /> <small class="muted">Lv {{ r.level }}</small></td><td class="num">{{ n(r.value) }}</td></tr></table>
      </div>
      <div>
        <h3><Icon name="skull" /> Rating gained</h3>
        <p v-if="!board.rating.length" class="muted small">No one has gained rating in the Blood Ranks yet today.</p>
        <table v-else class="data"><tr v-for="(r, i) in board.rating" :key="r.name" :class="{ 'my-row': r.is_me }"><td class="muted">{{ i + 1 }}</td><td><PlayerName :name="r.name" /></td><td class="num">+{{ n(r.value) }}</td></tr></table>
      </div>
      <div>
        <h3><Icon name="crate" /> Pulls of the day</h3>
        <p v-if="!board.pulls.length" class="muted small">No crates opened yet today.</p>
        <table v-else class="data"><tr v-for="(p, i) in board.pulls" :key="i" :class="{ 'my-row': p.is_me }"><td><span :class="['badge', rarityClass(p.rarity)]">{{ p.rarity_name }}</span> <b>{{ p.item }}</b><div class="muted small"><PlayerName :name="p.name" /> · {{ p.crate }}</div></td></tr></table>
      </div>
    </div>
  </div>
  <div v-if="session.character" class="grid-2">
    <div class="card">
      <h2>Your standing</h2>
      <div class="stat-grid">
        <div class="stat"><div class="k">Level</div><div class="v">{{ session.character.level }} <small class="muted">{{ n(session.character.exp) }}/{{ n(session.character.exp_to_next) }} xp</small></div></div>
        <div class="stat"><div class="k">Rating</div><div class="v">{{ session.character.rating }}</div></div>
        <div class="stat"><div class="k">Attack</div><div class="v">{{ session.character.atk }} <small class="muted">base {{ session.character.base.atk }}</small></div></div>
        <div class="stat"><div class="k">Defence</div><div class="v">{{ session.character.def }} <small class="muted">base {{ session.character.base.def }}</small></div></div>
      </div>
    </div>
    <div class="card">
      <h2>How to play</h2>
      <ul class="small">
        <li><b>Hunt</b>: searching is free and a fight costs 10 energy. If you're left for dead you lose all your energy. Energy and health come back over time.</li>
        <li>Tap any item or creature name to see its stats. Equip gear from your <RouterLink to="/character#bags">bags</RouterLink> on the Character page.</li>
        <li>Creatures sometimes drop <b>crates</b>. Open them from your <RouterLink :to="{ path: '/character', query: { tab: 'crates' }, hash: '#bags' }">bags</RouterLink> with keys from the <RouterLink to="/shop">shop</RouterLink>.</li>
        <li><b>Blood Ranks</b> cost 30 energy. Winners take 15% of the loser's silver. Beaten players are shielded for an hour. New players are shielded for their first 48 hours, until they attack someone.</li>
        <li>Playing on Discord? Link your account in <RouterLink to="/settings">Settings</RouterLink> and use the bot's slash commands.</li>
      </ul>
    </div>
    <div class="card">
      <h2>Bring tradeGame to your Discord</h2>
      <p class="small">Add the bot to a server you manage. Everyone there can play with slash commands, and raids and world bosses are posted with buttons to strike them and the loot when they fall.</p>
      <p class="small muted">After adding it, run <code>/setup channel</code> to choose where it posts. You need the Manage Server permission.</p>
      <a class="btn btn-discord" :href="BOT_INVITE_URL" target="_blank" rel="noopener">Add the bot to your server</a>
    </div>
  </div>
</template>
