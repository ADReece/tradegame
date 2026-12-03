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
import { usePlayers, type FightResult, type PendingAttack } from '../stores/players'
import { realtime } from '../realtime'
import { useSession } from '../stores/session'
import { useFlash } from '../stores/flash'
import { n } from '../format'
import type { ActionResult } from '../api/types'

const players = usePlayers()
const session = useSession()
const flash = useFlash()
const router = useRouter()
const route = useRoute()
const { busy, run } = useAction()
// Your attack, while its target has a few seconds to counter.
const waiting = ref<PendingAttack | null>(null)
const now = ref(Date.now())
let waitTimer: number | undefined
let clockTimer: number | undefined
const secondsLeft = computed(() => (waiting.value ? Math.max(0, Math.ceil((new Date(waiting.value.resolves_at).getTime() - now.value) / 1000)) : 0))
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
type AttackReply = FightResult | (ActionResult & { pending: PendingAttack })
async function attack(name: string) {
  const r = await run(() => post<AttackReply>(`/players/${encodeURIComponent(name)}/attack`))
  players.previewing = null
  if (!r) return
  if ('pending' in r && r.pending) wait(r.pending)
  else players.showResult(r as FightResult)
}
function wait(p: PendingAttack) {
  waiting.value = p
  now.value = Date.now()
  clearInterval(clockTimer)
  clockTimer = window.setInterval(() => (now.value = Date.now()), 250)
  clearTimeout(waitTimer)
  waitTimer = window.setTimeout(() => settle(p.id), Math.max(0, new Date(p.resolves_at).getTime() - Date.now()) + 300)
}
function stopWaiting() {
  waiting.value = null
  clearTimeout(waitTimer)
  clearInterval(clockTimer)
}
// Asks how it went: when the window closes, or as soon as the game says it's over (they countered).
async function settle(id: number) {
  if (waiting.value?.id !== id) return
  clearTimeout(waitTimer)
  try {
    const r = session.apply(await post<AttackReply>(`/attacks/${id}/resolve`))
    if ('pending' in r && r.pending) {
      waitTimer = window.setTimeout(() => settle(id), 1000)
      return
    }
    stopWaiting()
    players.showResult(r as FightResult)
  } catch (e) {
    stopWaiting()
    flash.error(e)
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
  const echo = realtime()
  if (echo && session.user) echo.private(`users.${session.user.id}`).listen('.pvp.settled', (e: { id: number }) => settle(e.id))
  document.addEventListener('click', onDoc)
  document.addEventListener('keydown', onKey)
  window.addEventListener('scroll', onScroll, true)
})
onUnmounted(() => {
  stopWaiting()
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

  <div v-if="waiting" class="modal-scrim">
    <div class="card modal fight-wait" role="dialog" aria-live="polite" :aria-label="`Attacking ${waiting.defender}`">
      <div class="card-head"><h2><Icon name="skull" /> Attacking {{ waiting.defender }}…</h2></div>
      <p class="small">They have <b>{{ secondsLeft }}s</b> to counter. If they do, they fight with +{{ waiting.counter_atk_pct }}% attack and you lose your defending bonus.</p>
      <div class="bar bar-energy" role="progressbar" :aria-valuenow="secondsLeft" aria-valuemin="0" :aria-valuemax="waiting.seconds">
        <span class="bar-fill" :style="{ width: (waiting.seconds ? (secondsLeft / waiting.seconds) * 100 : 0) + '%', transition: 'width .25s linear' }"></span>
      </div>
    </div>
  </div>

  <div v-if="players.result" class="modal-scrim" @click.self="players.result = null">
    <div :class="['card', 'modal', 'fight', 'fight-' + players.result.outcome]" role="dialog" aria-label="Fight result">
      <div class="card-head">
        <h2><b :class="{ win: players.result.outcome === 'win', loss: players.result.outcome === 'loss' }">{{ { win: 'Victory', loss: 'Defeat', draw: 'A draw' }[players.result.outcome] }}</b> vs {{ players.result.defender.name }}</h2>
        <button class="chat-close" aria-label="Close" @click="players.result = null">×</button>
      </div>
      <p v-if="players.result.countered" class="small muted"><Icon name="sword" /> {{ players.result.log[0]?.data?.counter ? 'Your counterattack.' : `${players.result.defender.name} countered your attack.` }}</p>
      <p v-if="players.result.outcome !== 'draw'" class="small"><Icon name="silver" /> {{ players.result.silver >= 0 ? '+' : '' }}{{ n(players.result.silver) }} · rating {{ players.result.rating_change > 0 ? '+' : '' }}{{ players.result.rating_change }}</p>
      <BattleLog :events="players.result.log" />
    </div>
  </div>
</template>
