<script setup lang="ts">
// The menu that opens when you click a player's name, plus the profile popup,
// attack preview and attack result it leads to. Mounted once in the app shell.
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Icon from './Icon.vue'
import BattleLog from './BattleLog.vue'
import AttackPreview from './AttackPreview.vue'
import PlayerProfile from './PlayerProfile.vue'
import { post } from '../api/client'
import { useAction } from '../action'
import { usePlayers } from '../stores/players'
import { useSession } from '../stores/session'
import { useFlash } from '../stores/flash'
import { n } from '../format'
import type { ActionResult } from '../api/types'

interface AttackResult extends ActionResult { outcome: 'win' | 'loss' | 'draw'; silver: number; rating_change: number; defender: { name: string } }

const players = usePlayers()
const session = useSession()
const flash = useFlash()
const router = useRouter()
const route = useRoute()
const { busy, run } = useAction()
const result = ref<AttackResult | null>(null)
const el = ref<HTMLElement>()

const isMe = computed(() => players.menu?.name === session.user?.name)
// Keep the menu on screen.
const pos = computed(() => {
  const m = players.menu
  if (!m) return {}
  return { left: Math.max(8, Math.min(m.x, window.innerWidth - 188)) + 'px', top: Math.max(8, Math.min(m.y, window.innerHeight - 200)) + 'px' }
})

function trade(name: string) {
  players.closeMenu()
  players.profile = null
  router.push({ path: '/trades', query: { to: name } })
}
async function invite(name: string) {
  players.closeMenu()
  const r = await run(() => post<object>('/party/invite', { name }))
  if (r) flash.show('success', `Party invite sent to ${name}.`)
}
async function attack(name: string) {
  const r = await run(() => post<AttackResult>(`/players/${encodeURIComponent(name)}/attack`))
  players.previewing = null
  if (r) {
    result.value = r
    players.attacks++
  }
}

function onDoc(e: MouseEvent) {
  if (players.menu && el.value && !el.value.contains(e.target as Node)) players.closeMenu()
}
function onKey(e: KeyboardEvent) {
  if (e.key === 'Escape') players.closeMenu()
}
const onScroll = () => players.closeMenu()
watch(() => route.fullPath, () => players.closeMenu())
onMounted(() => {
  document.addEventListener('click', onDoc)
  document.addEventListener('keydown', onKey)
  window.addEventListener('scroll', onScroll, true)
})
onUnmounted(() => {
  document.removeEventListener('click', onDoc)
  document.removeEventListener('keydown', onKey)
  window.removeEventListener('scroll', onScroll, true)
})
</script>

<template>
  <div v-if="players.menu" ref="el" class="player-menu" role="menu" :style="pos" :aria-label="players.menu.name">
    <div class="player-menu-name">{{ players.menu.name }}</div>
    <button type="button" role="menuitem" @click="players.showProfile(players.menu.name)"><Icon name="user" /> Profile</button>
    <template v-if="!isMe">
      <button v-if="!players.menu.isBot" type="button" role="menuitem" @click="players.whisper(players.menu.name)"><Icon name="chat" /> Whisper</button>
      <button v-if="!players.menu.isBot" type="button" role="menuitem" @click="trade(players.menu.name)"><Icon name="bag" /> Trade</button>
      <button v-if="!players.menu.isBot" type="button" role="menuitem" @click="invite(players.menu.name)"><Icon name="user" /> Invite to party</button>
      <button type="button" role="menuitem" class="danger" @click="players.previewAttack(players.menu.name)"><Icon name="skull" /> Attack</button>
    </template>
  </div>

  <PlayerProfile v-if="players.profile" :key="players.profile" :name="players.profile" @close="players.profile = null" @whisper="players.whisper" @trade="trade" @attack="players.previewAttack" />
  <AttackPreview v-if="players.previewing" :name="players.previewing" :busy="busy" @attack="attack(players.previewing!)" @close="players.previewing = null" />

  <div v-if="result" class="modal-scrim" @click.self="result = null">
    <div :class="['card', 'modal', 'fight', 'fight-' + result.outcome]" role="dialog" aria-label="Fight result">
      <div class="card-head">
        <h2><b :class="{ win: result.outcome === 'win', loss: result.outcome === 'loss' }">{{ { win: 'Victory', loss: 'Defeat', draw: 'A draw' }[result.outcome] }}</b> vs {{ result.defender.name }}</h2>
        <button class="chat-close" aria-label="Close" @click="result = null">×</button>
      </div>
      <p v-if="result.outcome !== 'draw'" class="small"><Icon name="silver" /> {{ result.silver >= 0 ? '+' : '' }}{{ n(result.silver) }} · rating {{ result.rating_change > 0 ? '+' : '' }}{{ result.rating_change }}</p>
      <BattleLog :events="result.log" />
    </div>
  </div>
</template>
