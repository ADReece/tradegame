<script setup lang="ts">
import type { LogEvent } from '../api/types'

defineProps<{ events: LogEvent[] }>()

// API event types -> the log line styles from the original game.
const KIND: Record<string, string> = {
  start: 'start', round: 'enemy-hit', player_hit: 'player-hit', enemy_hit: 'enemy-hit', win: 'win', loss: 'loss', draw: 'draw',
  silver: 'reward', xp: 'reward', level_up: 'levelup', loot: 'loot', crate: 'crate', jackpot: 'crate', consume: 'info', equip: 'info',
  summary: 'info', slain: 'win',
}
</script>

<template>
  <div v-if="events.length" class="log" aria-live="polite">
    <div v-for="(e, i) in events" :key="i" :class="['log-line', 'log-' + (KIND[e.type] ?? 'info')]" :style="{ animationDelay: Math.min(i, 30) * 35 + 'ms' }">
      <span v-if="typeof e.data.round === 'number'" class="r">R{{ e.data.round }}</span> {{ e.message }}
    </div>
  </div>
</template>
