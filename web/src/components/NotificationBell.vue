<script setup lang="ts">
// The game's private notices to you (fights, parties, trades, pets, admin): a bell with an unread count and a dropdown.
import { onMounted, onUnmounted, ref } from 'vue'
import ChatText from './ChatText.vue'
import Icon from './Icon.vue'
import { get, post } from '../api/client'
import { useAction } from '../action'
import { n } from '../format'
import { realtime } from '../realtime'
import { useSession } from '../stores/session'
import { timeAgo } from '../format'
import type { ActionResult, ChatMessage } from '../api/types'

const session = useSession()
const open = ref(false)
const items = ref<ChatMessage[]>([])
const unread = ref(0)
// How many notices have silver or items waiting.
const toCollect = ref(0)
const { busy, run } = useAction()
const seenId = ref(0)
// What was unread when you opened it stays highlighted while it's open.
const highlightAbove = ref(0)
const root = ref<HTMLElement | null>(null)
let timer: number | undefined

async function load() {
  try {
    const r = await get<{ notifications: ChatMessage[]; unread: number; seen_id: number; to_collect: number }>('/notifications')
    items.value = r.notifications
    unread.value = r.unread
    toCollect.value = r.to_collect
    seenId.value = r.seen_id
  } catch { /* try again later */ }
}
async function toggle() {
  open.value = !open.value
  highlightAbove.value = seenId.value
  if (open.value && unread.value) {
    unread.value = 0
    try { seenId.value = (await post<{ seen_id: number }>('/notifications/read')).seen_id } catch { /* the count comes back on the next load */ }
  }
}
function arrived(m: ChatMessage) {
  if (!m.system || !m.whisper || items.value.some((x) => x.id === m.id)) return
  items.value.unshift(m)
  // Keep older notices that still have something to collect.
  items.value = items.value.filter((x, i) => i < 40 || (x.parcel && !x.parcel.collected))
  if (m.parcel && !m.parcel.collected) toCollect.value++
  if (open.value) post('/notifications/read').catch(() => {})
  else unread.value++
}
async function collect(m: ChatMessage) {
  if (await run(() => post<ActionResult>(`/notifications/parcels/${m.parcel!.id}/collect`))) {
    m.parcel!.collected = true
    toCollect.value = Math.max(0, toCollect.value - 1)
  }
}
async function collectAll() {
  if (await run(() => post<ActionResult>('/notifications/collect'))) {
    items.value.forEach((m) => { if (m.parcel) m.parcel.collected = true })
    toCollect.value = 0
  }
}
const contents = (m: ChatMessage) => [
  m.parcel?.silver ? `${n(m.parcel.silver)} silver` : '',
  m.parcel?.item ? `${m.parcel.item.name}${m.parcel.quantity > 1 ? ' ×' + m.parcel.quantity : ''}` : '',
].filter(Boolean).join(' and ')
const outside = (e: MouseEvent) => { if (open.value && root.value && !root.value.contains(e.target as Node)) open.value = false }
const esc = (e: KeyboardEvent) => { if (e.key === 'Escape') open.value = false }

onMounted(() => {
  load()
  const echo = realtime()
  if (echo && session.user) echo.private(`users.${session.user.id}`).listen('.chat.message', arrived)
  // Websockets deliver instantly; this catches anything missed (or everything, without them).
  timer = window.setInterval(() => !document.hidden && load(), echo ? 60000 : 15000)
  document.addEventListener('click', outside)
  document.addEventListener('keydown', esc)
})
onUnmounted(() => {
  clearInterval(timer)
  if (session.user) realtime()?.private(`users.${session.user.id}`).stopListening('.chat.message', arrived)
  document.removeEventListener('click', outside)
  document.removeEventListener('keydown', esc)
})
</script>

<template>
  <div ref="root" class="bell">
    <button type="button" class="bell-btn" :aria-label="unread ? `Notifications, ${unread} unread` : 'Notifications'" :aria-expanded="open" @click="toggle">
      <Icon name="bell" /><span v-if="unread || toCollect" class="bell-count">{{ (unread || toCollect) > 99 ? '99+' : unread || toCollect }}</span>
    </button>
    <div v-if="open" class="bell-menu" role="dialog" aria-label="Notifications">
      <div class="bell-head">Notifications<button v-if="toCollect > 1" type="button" class="btn btn-sm" :disabled="busy" @click="collectAll">Collect all ({{ toCollect }})</button></div>
      <p v-if="!items.length" class="muted small bell-empty">Nothing yet. Fights, party news, trades and pets will show up here.</p>
      <ul v-else>
        <li v-for="m in items" :key="m.id" :class="{ unread: m.id > highlightAbove }">
          <div><ChatText :message="m" floating /></div>
          <div v-if="m.parcel && contents(m)" class="bell-parcel">
            <span class="small"><Icon v-if="m.parcel.silver" name="silver" /> {{ contents(m) }}</span>
            <span v-if="m.parcel.collected" class="muted small">Collected</span>
            <button v-else type="button" class="btn btn-sm" :disabled="busy" @click="collect(m)">Collect</button>
          </div>
          <div class="muted small">{{ timeAgo(m.sent_at) }}</div>
        </li>
      </ul>
    </div>
  </div>
</template>
