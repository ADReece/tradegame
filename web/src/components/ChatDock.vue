<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { usePlayers } from '../stores/players'
import Icon from './Icon.vue'
import ItemTag from './ItemTag.vue'
import { ApiError, get, post } from '../api/client'
import { realtime } from '../realtime'
import { useSession } from '../stores/session'
import type { ChatMessage } from '../api/types'

const session = useSession()
const messages = ref<ChatMessage[]>([])
const open = ref(localStore('open') === '1' && window.innerWidth > 900)
const filter = ref<'all' | 'whisper'>('all')
const text = ref('')
const error = ref('')
const sending = ref(false)
const seen = ref(Number(localStore('seen') ?? 0))
const log = ref<HTMLElement>()
const input = ref<HTMLInputElement>()
let timer: number | undefined
let lastId = 0

function localStore(k: string, v?: string): string | null {
  try {
    if (v === undefined) return localStorage.getItem('chat.' + k)
    localStorage.setItem('chat.' + k, v)
  } catch { /* private mode */ }
  return null
}

const visible = computed(() => (filter.value === 'whisper' ? messages.value.filter((m) => m.whisper) : messages.value))
const unread = computed(() => messages.value.filter((m) => m.id > seen.value && m.from !== session.user?.name))
const unreadWhispers = computed(() => unread.value.some((m) => m.whisper))
// An announcement's text split around the linked player and item names.
type Part = { kind: 'text' | 'player' | 'item'; text: string }
function parts(m: ChatMessage): Part[] {
  let out: Part[] = [{ kind: 'text', text: m.text }]
  const link = (name: string | null | undefined, kind: Part['kind']) => {
    if (!name) return
    out = out.flatMap((p) => {
      const i = p.kind === 'text' ? p.text.indexOf(name) : -1
      return i < 0 ? [p] : [{ kind: 'text', text: p.text.slice(0, i) }, { kind, text: name }, { kind: 'text', text: p.text.slice(i + name.length) }]
    })
  }
  link(m.item?.name, 'item')
  link(m.about, 'player')
  return out.filter((p) => p.text !== '')
}
const hhmm = (iso: string) => new Date(iso).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' })

function add(list: ChatMessage[]) {
  const stick = !log.value || log.value.scrollHeight - log.value.scrollTop - log.value.clientHeight < 60
  for (const m of list) {
    if (m.id <= lastId) continue
    lastId = Math.max(lastId, m.id)
    if (m.system && m.whisper) continue // game notices go to the bell, not chat
    messages.value.push(m)
    lastId = m.id
  }
  if (messages.value.length > 200) messages.value.splice(0, messages.value.length - 200)
  if (open.value) markSeen()
  if (stick) nextTick(() => log.value && (log.value.scrollTop = log.value.scrollHeight))
}

function markSeen() {
  seen.value = lastId
  localStore('seen', String(lastId))
}

async function poll() {
  try {
    add((await get<{ messages: ChatMessage[] }>('/chat', { after: lastId })).messages)
  } catch { /* try again next tick */ }
}

function schedule() {
  clearTimeout(timer)
  if (document.hidden) return
  // Websockets deliver instantly; polling is the fallback (and catches anything missed).
  const live = !!realtime()
  timer = window.setTimeout(async () => { await poll(); schedule() }, live ? 30000 : open.value ? 3000 : 15000)
}

function toggle(v = !open.value) {
  open.value = v
  localStore('open', v ? '1' : '0')
  if (v) {
    markSeen()
    nextTick(() => {
      log.value && (log.value.scrollTop = log.value.scrollHeight)
      if (window.innerWidth > 900) input.value?.focus()
    })
  }
  schedule()
}

const players = usePlayers()
// "Whisper" from a player's name menu or profile anywhere in the app.
watch(() => players.whisperTo, (name) => {
  if (!name) return
  players.whisperTo = null
  if (!open.value) toggle(true)
  nextTick(() => whisper(name))
})

function whisper(name: string | null) {
  if (!name || name === session.user?.name) return
  text.value = `/w ${name} `
  input.value?.focus()
}

async function send() {
  const t = text.value.trim()
  if (!t || sending.value) return
  sending.value = true
  error.value = ''
  try {
    const r = await post<{ message: ChatMessage }>('/chat', { text: t })
    add([r.message])
    const keep = t.match(/^\/(w|whisper|msg|tell)\s+\S+\s/i)
    text.value = keep ? keep[0] : ''
  } catch (e) {
    error.value = e instanceof ApiError ? e.message : 'Could not send. Check your connection.'
    setTimeout(() => (error.value = ''), 6000)
  } finally {
    sending.value = false
  }
}

function onKey(e: KeyboardEvent) {
  if (e.key === 'Escape' && open.value) toggle(false)
}
function onVisibility() {
  if (!document.hidden) poll().then(schedule)
}

onMounted(async () => {
  await poll()
  if (localStore('seen') === null) markSeen() // first visit ever: existing history counts as read
  schedule()
  const echo = realtime()
  echo?.channel('chat.world').listen('.chat.message', (m: ChatMessage) => add([m]))
  if (echo && session.user) echo.private(`users.${session.user.id}`).listen('.chat.message', (m: ChatMessage) => add([m]))
  document.addEventListener('keydown', onKey)
  document.addEventListener('visibilitychange', onVisibility)
})
onUnmounted(() => {
  clearTimeout(timer)
  document.removeEventListener('keydown', onKey)
  document.removeEventListener('visibilitychange', onVisibility)
})
</script>

<template>
  <div :class="['chat', { 'is-open': open }]">
    <button v-if="!open" type="button" class="chat-toggle" :aria-expanded="open" @click="toggle(true)">
      <Icon name="chat" /><span>Chat</span><span v-if="unread.length" :class="['chat-unread', { 'has-whisper': unreadWhispers }]">{{ unread.length > 99 ? '99+' : unread.length }}</span>
    </button>
    <section v-else class="chat-panel" aria-label="Chat">
      <header class="chat-head">
        <div class="chat-filter" role="tablist">
          <button type="button" role="tab" :aria-selected="filter === 'all'" @click="filter = 'all'">World</button>
          <button type="button" role="tab" :aria-selected="filter === 'whisper'" @click="filter = 'whisper'">Whispers</button>
        </div>
        <button type="button" class="chat-close" aria-label="Close chat" @click="toggle(false)">×</button>
      </header>
      <ol ref="log" class="chat-log" aria-live="polite">
        <li v-for="m in visible" :key="m.id" :class="['chat-msg', { 'is-system': m.system, 'is-whisper': m.whisper, 'is-mine': m.from === session.user?.name }]">
          <time>{{ hhmm(m.sent_at) }}</time>
          <template v-if="m.system && (m.item || m.about)">{{ ' ' }}<template v-for="(p, i) in parts(m)" :key="i"><ItemTag v-if="p.kind === 'item' && m.item" :item="m.item" floating /><button v-else-if="p.kind === 'player'" type="button" class="chat-name" @click.stop="players.openMenu(p.text, $event)">{{ p.text }}</button><template v-else>{{ p.text }}</template></template></template>
          <template v-else-if="m.system"> {{ m.text }}</template>
          <template v-else-if="m.whisper">
            <span class="chat-dir">{{ m.from === session.user?.name ? ' To ' : ' From ' }}</span>
            <button type="button" class="chat-name" @click.stop="players.openMenu((m.from === session.user?.name ? m.to : m.from)!, $event)">{{ m.from === session.user?.name ? m.to : m.from }}</button>: <span class="chat-text">{{ m.text }}</span>
          </template>
          <template v-else>
            {{ ' ' }}<button type="button" :class="['chat-name', { 'chat-self': m.from === session.user?.name }]" @click.stop="m.from && players.openMenu(m.from, $event)">{{ m.from }}</button>: <span class="chat-text">{{ m.text }}</span>
          </template>
        </li>
        <li v-if="error" class="chat-msg is-error">{{ error }}</li>
      </ol>
      <form class="chat-form" autocomplete="off" @submit.prevent="send">
        <input ref="input" v-model="text" type="text" maxlength="340" placeholder="Say something…" aria-label="Chat message" enterkeyhint="send" />
        <button class="btn btn-sm" :disabled="sending">Send</button>
      </form>
      <div class="chat-hint"><code>/w name msg</code> to whisper · <code>/r msg</code> to reply · click a name for profile, whisper, trade or attack</div>
    </section>
  </div>
</template>
