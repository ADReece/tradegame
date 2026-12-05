<script setup lang="ts">
// Press "/" (or click the search button) to find players, items, creatures and pages.
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRouter, type RouteLocationMatched, type RouteLocationRaw } from 'vue-router'
import Icon from './Icon.vue'
import Sigil from './Sigil.vue'
import { get } from '../api/client'
import { rarityClass } from '../format'
import { matchPages, viewKey, type Page } from '../nav'
import { usePlayers } from '../stores/players'
import { useSession } from '../stores/session'
import type { Enemy, Item, Player } from '../api/types'

type Hit =
  | { kind: 'page'; key: string; page: Page }
  | { kind: 'player'; key: string; player: Player }
  | { kind: 'item'; key: string; item: Item }
  | { kind: 'enemy'; key: string; enemy: Enemy }

const GROUPS = { page: 'Pages', player: 'Players', item: 'Items', enemy: 'Creatures' } as const

const router = useRouter()
const players = usePlayers()
const session = useSession()
const open = ref(false)
const q = ref('')
const found = ref<{ players: Player[]; items: Item[]; enemies: Enemy[] }>({ players: [], items: [], enemies: [] })
const loading = ref(false)
const active = ref(0)
const input = ref<HTMLInputElement | null>(null)
const list = ref<HTMLElement | null>(null)
let typing: number | undefined
let asked = 0

const hits = computed<Hit[]>(() => [
  ...matchPages(q.value, !!session.user?.is_admin).map((page) => ({ kind: 'page' as const, key: 'page:' + page.to + page.label, page })),
  ...found.value.players.map((player) => ({ kind: 'player' as const, key: 'player:' + player.id, player })),
  ...found.value.items.map((item) => ({ kind: 'item' as const, key: 'item:' + item.id, item })),
  ...found.value.enemies.map((enemy) => ({ kind: 'enemy' as const, key: 'enemy:' + enemy.id, enemy })),
])
const startsGroup = (i: number) => i === 0 || hits.value[i - 1].kind !== hits.value[i].kind

function show() {
  open.value = true
  nextTick(() => input.value?.select())
}
function close() {
  open.value = false
  clearTimeout(typing)
}

watch(q, (text) => {
  active.value = 0
  clearTimeout(typing)
  const term = text.trim()
  if (!term) {
    found.value = { players: [], items: [], enemies: [] }
    loading.value = false
    return
  }
  loading.value = true
  typing = window.setTimeout(async () => {
    const mine = ++asked
    try {
      const r = await get<typeof found.value>('/search', { q: term })
      if (mine === asked) found.value = r
    } catch { /* keep the last results */ } finally {
      if (mine === asked) loading.value = false
    }
  }, 200)
})

// Pages read their path and query when they open, so going somewhere on the
// page you're already on reopens it; the router won't scroll to a hash there either.
async function go(to: RouteLocationRaw) {
  const target = router.resolve(to)
  const view = (m: RouteLocationMatched[]) => m[m.length - 1]?.components?.default
  const samePage = view(target.matched) === view(router.currentRoute.value.matched)
  await router.push(to)
  if (!samePage) return
  viewKey.value++
  if (target.hash) scrollWhenShown(target.hash)
}
function scrollWhenShown(hash: string, tries = 60) {
  const el = document.querySelector(hash)
  if (el) window.scrollTo({ top: el.getBoundingClientRect().top + window.scrollY - 70 })
  else if (tries > 0) setTimeout(() => scrollWhenShown(hash, tries - 1), 50)
}

function pick(h: Hit | undefined) {
  if (!h) return
  close()
  if (h.kind === 'page') go(h.page.to)
  else if (h.kind === 'player') players.showProfile(h.player.name)
  else if (h.kind === 'item') go({ path: '/auctions', query: { show: h.item.id } })
  else go(h.enemy.is_boss ? '/raids' : { path: '/bestiary', query: { enemy: h.enemy.id } })
}

function move(by: number) {
  const count = hits.value.length
  if (!count) return
  active.value = (active.value + by + count) % count
  nextTick(() => list.value?.querySelector('.sp-hit.active')?.scrollIntoView({ block: 'nearest' }))
}

function onInputKey(e: KeyboardEvent) {
  if (e.key === 'ArrowDown') { e.preventDefault(); move(1) }
  else if (e.key === 'ArrowUp') { e.preventDefault(); move(-1) }
  else if (e.key === 'Enter') { e.preventDefault(); pick(hits.value[active.value]) }
  else if (e.key === 'Escape') { e.preventDefault(); close() }
}

/** True while typing somewhere, so "/" still types a slash there. */
function typingInField(t: EventTarget | null): boolean {
  const el = t as HTMLElement | null
  return !!el && (el.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName))
}
function onKey(e: KeyboardEvent) {
  if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey || open.value || typingInField(e.target)) return
  e.preventDefault()
  show()
}
onMounted(() => document.addEventListener('keydown', onKey))
onUnmounted(() => { document.removeEventListener('keydown', onKey); clearTimeout(typing) })
defineExpose({ show })
</script>

<template>
  <button type="button" class="search-btn" title="Search (press /)" aria-label="Search" @click="show"><Icon name="search" /><span class="search-btn-text">Search</span><kbd>/</kbd></button>
  <Teleport to="body">
    <div v-if="open" class="modal-scrim search-scrim" @click.self="close">
      <div class="card search-palette" role="dialog" aria-modal="true" aria-label="Search">
        <div class="sp-field">
          <Icon name="search" />
          <input ref="input" v-model="q" type="search" placeholder="Search players, items, creatures, pages…" aria-label="Search" autocomplete="off" spellcheck="false"
            role="combobox" aria-controls="sp-results" :aria-expanded="hits.length > 0" :aria-activedescendant="hits[active] ? 'sp-' + active : undefined" @keydown="onInputKey" />
          <kbd>Esc</kbd>
        </div>
        <div id="sp-results" ref="list" class="sp-results" role="listbox">
          <p v-if="!q.trim()" class="muted small sp-note">Type a name. ↑ ↓ to choose, Enter to open.</p>
          <p v-else-if="!hits.length && !loading" class="muted small sp-note">Nothing matches “{{ q.trim() }}”.</p>
          <template v-for="(h, i) in hits" :key="h.key">
            <div v-if="startsGroup(i)" class="sp-group">{{ GROUPS[h.kind] }}</div>
            <button :id="'sp-' + i" type="button" role="option" :aria-selected="i === active" :class="['sp-hit', { active: i === active }]" @mousemove="active = i" @click="pick(h)">
              <template v-if="h.kind === 'page'">
                <Icon :name="h.page.icon" /><span class="sp-name">{{ h.page.label }}</span><span class="sp-meta">{{ h.page.to.split(/[?#]/)[0] }}</span>
              </template>
              <template v-else-if="h.kind === 'player'">
                <Sigil :name="h.player.name" /><span class="sp-name">{{ h.player.name }}<span v-if="h.player.is_me" class="muted"> (you)</span></span>
                <span v-if="h.player.is_bot" class="pill">bot</span><span class="sp-meta">Lv {{ h.player.level }} · {{ h.player.rating }} rating</span>
              </template>
              <template v-else-if="h.kind === 'item'">
                <Icon name="bag" /><span :class="['sp-name', rarityClass(h.item.rarity)]">{{ h.item.name }}</span><span class="sp-meta">{{ h.item.rarity ? h.item.rarity_name + ' ' : '' }}{{ h.item.slot_name }}<template v-if="h.item.use_action === 'Wear'"> · req {{ h.item.level_req }}</template></span>
              </template>
              <template v-else>
                <Icon :name="h.enemy.is_boss ? 'boss' : 'skull'" /><span :class="['sp-name', rarityClass(h.enemy.rarity)]">{{ h.enemy.name }}</span><span class="sp-meta">Lv {{ h.enemy.level }}{{ h.enemy.is_boss ? ' boss' : ' · ' + h.enemy.zone }}</span>
              </template>
            </button>
          </template>
        </div>
      </div>
    </div>
  </Teleport>
</template>
