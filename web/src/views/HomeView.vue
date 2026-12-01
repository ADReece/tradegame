<script setup lang="ts">
import { RouterLink } from 'vue-router'
import Icon from '../components/Icon.vue'
import { post } from '../api/client'
import { useAction } from '../action'
import { useFlash } from '../stores/flash'
import { useSession } from '../stores/session'
import { n } from '../format'
import type { ActionResult } from '../api/types'

const session = useSession()
const flash = useFlash()
const { busy, run } = useAction()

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
        <li><b>Hunt</b> costs 2 energy to search and 5 to fight. Losing costs 8. Energy and health come back over time.</li>
        <li>Tap any item or creature name to see its stats. Equip gear from your <RouterLink to="/character#bags">bags</RouterLink> on the Character page.</li>
        <li>Creatures sometimes drop <b>crates</b>. Open them from your <RouterLink :to="{ path: '/character', query: { tab: 'crates' }, hash: '#bags' }">bags</RouterLink> with keys from the <RouterLink to="/shop">shop</RouterLink>.</li>
        <li><b>Blood Ranks</b> cost 30 energy. Winners take 15% of the loser's silver. Beaten players are shielded for an hour. New players are shielded for their first 48 hours, until they attack someone.</li>
        <li>Playing on Discord? Link your account in <RouterLink to="/settings">Settings</RouterLink> and use the bot's slash commands.</li>
      </ul>
    </div>
  </div>
</template>
