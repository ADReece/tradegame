<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { useSession } from '../stores/session'
import { n } from '../format'
import type { EncounterStrike } from '../api/types'

/** A hunt encounter's live log: every bout by anyone in the fight, newest first. */
const props = defineProps<{ feed: EncounterStrike[]; enemy: string }>()
const session = useSession()
const myName = computed(() => session.character?.name)

const now = ref(Date.now())
let tick: number | undefined
onMounted(() => { tick = window.setInterval(() => (now.value = Date.now()), 5000) })
onUnmounted(() => clearInterval(tick))
const ago = (iso: string | null) => {
  const s = iso ? Math.max(0, Math.round((now.value - new Date(iso).getTime()) / 1000)) : 0
  return s < 60 ? `${s}s` : s < 3600 ? `${Math.floor(s / 60)}m` : `${Math.floor(s / 3600)}h`
}
const END = { win: (e: string) => ` The ${e} falls!`, loss: () => ' Knocked down.', draw: (e: string) => ` The ${e} breaks off.` }
function line(s: EncounterStrike) {
  const allies = s.allies.length ? `, with ${s.allies.map((a) => `${a.name} (${n(a.damage)})`).join(' and ')} alongside` : ''
  return `${s.name ?? 'Someone'} fights the ${props.enemy} for ${s.rounds} ${s.rounds === 1 ? 'round' : 'rounds'}: ${n(s.damage)} damage${s.taken ? `, taking ${n(s.taken)}` : ''}${allies}.${END[s.outcome](props.enemy)}`
}
</script>

<template>
  <div class="raid-feed-wrap">
    <h3>Live log</h3>
    <p v-if="!feed.length" class="muted small">No blows struck yet.</p>
    <div v-else class="log raid-feed" aria-live="polite">
      <div v-for="s in feed" :key="s.id" :class="['log-line', s.outcome === 'win' ? 'log-win' : s.outcome === 'loss' ? 'log-loss' : 'log-player-hit', { 'my-strike': s.name === myName }]">
        <span class="muted small feed-ago">{{ ago(s.at) }}</span> {{ line(s) }}
      </div>
    </div>
  </div>
</template>
