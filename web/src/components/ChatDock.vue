<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { usePlayers } from '../stores/players'
import Icon from './Icon.vue'
import ChatText from './ChatText.vue'
import { ApiError, del, get, post } from '../api/client'
import { askConfirm } from '../confirm'
import { realtime } from '../realtime'
import { onNotice } from '../notices'
import { useSession } from '../stores/session'
import type { ChatMessage } from '../api/types'

const session = useSession()
const messages = ref<ChatMessage[]>([])
const open = ref(localStore('open') === '1' && window.innerWidth > 900)
const filter = ref<'all' | 'guild' | 'whisper'>('all')
// Your guild, for its tab and live channel.
const guild = ref<{ id: number; name: string; tag: string } | null>(null)
const text = ref('')
const error = ref('')
const sending = ref(false)
const seen = ref(Number(localStore('seen') ?? 0))
const log = ref<HTMLElement>()
const input = ref<HTMLInputElement>()
let timer: number | undefined
let lastId = 0
const mutedUntil = ref<string | null>(null)
const muted = computed(() => !!mutedUntil.value && new Date(mutedUntil.value).getTime() > Date.now())

function localStore(k: string, v?: string): string | null {
  try {
    if (v === undefined) return localStorage.getItem('chat.' + k)
    localStorage.setItem('chat.' + k, v)
  } catch { /* private mode */ }
  return null
}

const visible = computed(() => (filter.value === 'whisper' ? messages.value.filter((m) => m.whisper) : filter.value === 'guild' ? messages.value.filter((m) => m.guild) : messages.value))
const unreadGuild = computed(() => unread.value.some((m) => m.guild))
const unread = computed(() => messages.value.filter((m) => m.id > seen.value && m.from !== session.user?.name))
const unreadWhispers = computed(() => unread.value.some((m) => m.whisper))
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

function drop(ids: number[]) {
  if (!ids.length) return
  const gone = new Set(ids)
  messages.value = messages.value.filter((m) => !gone.has(m.id))
}

// Moderation (admins only): remove a message, mute or unmute its sender.
const modFor = ref<number | null>(null)
const muteMinutes = ref<number[]>([])
const purge = ref(false)
const modBusy = ref(false)
const duration = (min: number) => (min % 10080 === 0 ? `${min / 10080}w` : min % 1440 === 0 ? `${min / 1440}d` : min % 60 === 0 ? `${min / 60}h` : `${min}m`)
async function openMod(m: ChatMessage) {
  modFor.value = modFor.value === m.id ? null : m.id
  purge.value = false
  if (modFor.value && !muteMinutes.value.length) {
    try { muteMinutes.value = (await get<{ mute_minutes: number[] }>('/admin/chat')).mute_minutes } catch { /* buttons stay hidden */ }
  }
}
async function moderate(fn: () => Promise<{ message: string }>) {
  modBusy.value = true
  try {
    const r = await fn()
    error.value = ''
    modFor.value = null
    return r
  } catch (e) {
    error.value = e instanceof ApiError ? e.message : 'That did not work. Check your connection.'
    setTimeout(() => (error.value = ''), 6000)
  } finally {
    modBusy.value = false
  }
}
async function removeMessage(m: ChatMessage) {
  if (await moderate(() => del<{ message: string }>(`/admin/chat/${m.id}`))) drop([m.id])
}
async function mute(m: ChatMessage, minutes: number) {
  if (!m.from) return
  const alsoPurge = purge.value
  const yes = await askConfirm({
    title: `Mute ${m.from}?`,
    body: `${m.from} won't be able to send messages for ${duration(minutes)}.`,
    warning: alsoPurge ? 'Their world messages from the last day will be removed for everyone.' : undefined,
    action: `Mute for ${duration(minutes)}`,
    danger: true,
  })
  if (!yes) return
  if (await moderate(() => post<{ message: string }>('/admin/chat/mute', { player: m.from, minutes, purge: alsoPurge })) && alsoPurge) poll()
}
async function unmute(m: ChatMessage) {
  if (m.from) await moderate(() => post<{ message: string }>('/admin/chat/unmute', { player: m.from }))
}

function markSeen() {
  seen.value = lastId
  localStore('seen', String(lastId))
}

async function poll() {
  try {
    const r = await get<{ messages: ChatMessage[]; removed?: number[]; muted_until?: string | null; guild?: { id: number; name: string; tag: string } | null }>('/chat', { after: lastId })
    setGuild(r.guild ?? null)
    add(r.messages)
    drop(r.removed ?? [])
    mutedUntil.value = r.muted_until ?? null
  } catch { /* try again next tick */ }
}

let guildChannel: string | null = null
function setGuild(g: { id: number; name: string; tag: string } | null) {
  guild.value = g
  const name = g ? `guilds.${g.id}` : null
  if (name === guildChannel) return
  const echo = realtime()
  if (echo && guildChannel) echo.leave(guildChannel)
  guildChannel = name
  if (echo && name) echo.private(name).listen('.chat.message', (m: ChatMessage) => add([m])).listen('.chat.removed', (e: { ids: number[] }) => drop(e.ids))
  if (!g) {
    messages.value = messages.value.filter((m) => !m.guild)
    if (filter.value === 'guild') filter.value = 'all'
  }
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
    // On the Guild tab, plain lines go to the guild; commands still work.
    const toGuild = filter.value === 'guild' && !t.startsWith('/')
    const r = await post<{ message: ChatMessage }>('/chat', toGuild ? { text: t, channel: 'guild' } : { text: t })
    add([r.message])
    const keep = t.match(/^\/(w|whisper|msg|tell)\s+\S+\s/i)
    text.value = keep ? keep[0] : ''
  } catch (e) {
    if (e instanceof ApiError && e.message.startsWith('You are muted')) poll()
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
  echo?.channel('chat.world').listen('.chat.message', (m: ChatMessage) => add([m])).listen('.chat.removed', (e: { ids: number[] }) => drop(e.ids))
  if (echo && session.user) echo.private(`users.${session.user.id}`).listen('.chat.message', (m: ChatMessage) => add([m])).listen('.chat.removed', (e: { ids: number[] }) => drop(e.ids))
  document.addEventListener('keydown', onKey)
  document.addEventListener('visibilitychange', onVisibility)
  stopGuildNotices = onNotice(() => poll(), 'guild.updated')
})
let stopGuildNotices: (() => void) | undefined
onUnmounted(() => {
  clearTimeout(timer)
  stopGuildNotices?.()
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
          <button v-if="guild" type="button" role="tab" :aria-selected="filter === 'guild'" :class="{ 'has-unread': unreadGuild && filter !== 'guild' }" @click="filter = 'guild'">Guild</button>
          <button type="button" role="tab" :aria-selected="filter === 'whisper'" @click="filter = 'whisper'">Whispers</button>
        </div>
        <button type="button" class="chat-close" aria-label="Close chat" @click="toggle(false)">×</button>
      </header>
      <ol ref="log" class="chat-log" aria-live="polite">
        <li v-for="m in visible" :key="m.id" :class="['chat-msg', { 'is-system': m.system, 'is-whisper': m.whisper, 'is-guild': m.guild, 'is-mine': m.from === session.user?.name }]">
          <time>{{ hhmm(m.sent_at) }}</time>
          <span v-if="m.guild && guild" class="chat-guild-tag">[{{ guild.tag }}]</span>
          <template v-if="m.system && (m.links?.length || m.item || m.about)">{{ ' ' }}<ChatText :message="m" floating /></template>
          <template v-else-if="m.system"> {{ m.text }}</template>
          <template v-else-if="m.whisper">
            <span class="chat-dir">{{ m.from === session.user?.name ? ' To ' : ' From ' }}</span>
            <button type="button" class="chat-name" @click.stop="players.openMenu((m.from === session.user?.name ? m.to : m.from)!, $event)">{{ m.from === session.user?.name ? m.to : m.from }}</button>: <span class="chat-text">{{ m.text }}</span>
          </template>
          <template v-else>
            {{ ' ' }}<button type="button" :class="['chat-name', { 'chat-self': m.from === session.user?.name }]" @click.stop="m.from && players.openMenu(m.from, $event)">{{ m.from }}</button>: <span class="chat-text">{{ m.text }}</span>
          </template>
          <button v-if="session.user?.is_admin" type="button" class="chat-mod-toggle" :aria-expanded="modFor === m.id" aria-label="Moderate message" title="Moderate" @click.stop="openMod(m)">⋯</button>
          <div v-if="modFor === m.id" class="chat-mod">
            <button type="button" class="btn btn-sm btn-danger" :disabled="modBusy" @click="removeMessage(m)">Delete message</button>
            <template v-if="!m.system && m.from && m.from !== session.user?.name">
              <span class="chat-mod-label">Mute {{ m.from }}:</span>
              <button v-for="min in muteMinutes" :key="min" type="button" class="btn btn-sm" :disabled="modBusy" @click="mute(m, min)">{{ duration(min) }}</button>
              <button type="button" class="btn btn-sm" :disabled="modBusy" @click="unmute(m)">Unmute</button>
              <label class="chat-mod-purge"><input v-model="purge" type="checkbox" /> also remove their messages from the last day</label>
            </template>
          </div>
        </li>
        <li v-if="error" class="chat-msg is-error">{{ error }}</li>
      </ol>
      <p v-if="muted" class="chat-muted">You are muted until {{ new Date(mutedUntil!).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) }}.</p>
      <form class="chat-form" autocomplete="off" @submit.prevent="send">
        <input ref="input" v-model="text" type="text" maxlength="340" :placeholder="muted ? 'You are muted' : filter === 'guild' ? `Say something to ${guild?.name ?? 'your guild'}…` : 'Say something…'" aria-label="Chat message" enterkeyhint="send" :disabled="muted" />
        <button class="btn btn-sm" :disabled="sending || muted">Send</button>
      </form>
      <div class="chat-hint"><code>/w name msg</code> to whisper · <code>/r msg</code> to reply ·<template v-if="guild"> <code>/g msg</code> for guild ·</template> click a name for profile, whisper, trade or attack</div>
    </section>
  </div>
</template>
