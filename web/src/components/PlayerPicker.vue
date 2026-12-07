<script setup lang="ts">
// Type-ahead player search: suggests matching players as you type and sets the model to the one you pick.
import { nextTick, ref, useId, watch } from 'vue'
import Icon from './Icon.vue'
import Sigil from './Sigil.vue'
import { get } from '../api/client'
import { timeAgo } from '../format'
import type { Player } from '../api/types'

const model = defineModel<string>({ required: true })
const props = withDefaults(defineProps<{ endpoint?: string; placeholder?: string }>(), { endpoint: '/trades/partners', placeholder: 'Start typing a player name…' })
const id = useId()
const text = ref(model.value)
const open = ref(false)
const hits = ref<Player[]>([])
const active = ref(0)
const loading = ref(false)
const input = ref<HTMLInputElement | null>(null)
let typing: number | undefined
let asked = 0

// Picked from outside (e.g. the Trade button on a profile).
watch(model, (v) => {
  if (v && v !== text.value) text.value = v
})

async function search() {
  const mine = ++asked
  const term = text.value.trim()
  loading.value = true
  try {
    const r = await get<{ players: Player[] }>(props.endpoint, term ? { q: term } : undefined)
    if (mine === asked) {
      hits.value = r.players
      active.value = 0
    }
  } catch { /* keep the last results */ } finally {
    if (mine === asked) loading.value = false
  }
}
function onInput() {
  open.value = true
  // Editing the name un-picks the player until you choose again.
  if (model.value && text.value !== model.value) model.value = ''
  clearTimeout(typing)
  typing = window.setTimeout(search, 180)
}
function onFocus() {
  open.value = true
  search()
}
function onBlur() {
  open.value = false
  const exact = hits.value.find((p) => p.name.toLowerCase() === text.value.trim().toLowerCase())
  if (!model.value && exact) pick(exact)
}
function pick(p: Player) {
  model.value = p.name
  text.value = p.name
  open.value = false
}
function clear() {
  model.value = ''
  text.value = ''
  nextTick(() => input.value?.focus())
  search()
}
function onKey(e: KeyboardEvent) {
  if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
    e.preventDefault()
    open.value = true
    if (hits.value.length) active.value = (active.value + (e.key === 'ArrowDown' ? 1 : -1) + hits.value.length) % hits.value.length
  } else if (e.key === 'Enter') {
    e.preventDefault()
    if (open.value && hits.value[active.value]) pick(hits.value[active.value])
  } else if (e.key === 'Escape') {
    open.value = false
  }
}
</script>

<template>
  <div :class="['pp', { picked: !!model }]">
    <div class="pp-field">
      <Sigil v-if="model" :name="model" />
      <Icon v-else name="search" />
      <input ref="input" v-model="text" type="search" :placeholder="placeholder" aria-label="Player name" autocomplete="off" spellcheck="false"
        role="combobox" :aria-controls="id" :aria-expanded="open" :aria-activedescendant="open && hits[active] ? `${id}-${active}` : undefined"
        @input="onInput" @focus="onFocus" @blur="onBlur" @keydown="onKey" />
      <button v-if="text" type="button" class="pp-clear" aria-label="Clear" @mousedown.prevent @click="clear">×</button>
    </div>
    <div v-if="open" :id="id" class="pp-list card" role="listbox">
      <p v-if="!hits.length" class="muted small sp-note">{{ loading ? 'Searching…' : text.trim() ? `No players match “${text.trim()}”.` : 'No other players yet.' }}</p>
      <div v-else-if="!text.trim()" class="sp-group">Recently online</div>
      <button v-for="(p, i) in hits" :id="`${id}-${i}`" :key="p.id" type="button" role="option" :aria-selected="i === active" :class="['sp-hit', { active: i === active }]"
        @mousedown.prevent @mousemove="active = i" @click="pick(p)">
        <Sigil :name="p.name" /><span class="sp-name">{{ p.name }}</span>
        <span class="sp-meta">Lv {{ p.level }}<template v-if="p.last_seen_at"> · seen {{ timeAgo(p.last_seen_at) }}</template></span>
      </button>
    </div>
  </div>
</template>
