<script setup lang="ts">
import { computed } from 'vue'
import ItemTag from './ItemTag.vue'
import type { Item, LogEvent } from '../api/types'

// items: the items the events mention; their names in the log become hoverable item links.
const props = defineProps<{ events: LogEvent[]; items?: Item[] }>()

// API event types -> the log line styles from the original game.
const KIND: Record<string, string> = {
  start: 'start', round: 'enemy-hit', player_hit: 'player-hit', enemy_hit: 'enemy-hit', win: 'win', loss: 'loss', draw: 'draw',
  silver: 'reward', xp: 'reward', level_up: 'levelup', loot: 'loot', crate: 'crate', jackpot: 'crate', consume: 'info', equip: 'info',
  summary: 'info', slain: 'win',
}

const byId = computed(() => new Map((props.items ?? []).map((i) => [i.id, i])))

/** The message split around the item it names: [before, item, after], or null when it names none. */
function parts(e: LogEvent): [string, Item, string] | null {
  const item = typeof e.data.item_id === 'number' ? byId.value.get(e.data.item_id) : undefined
  const at = item ? e.message.indexOf(item.name) : -1
  return item && at >= 0 ? [e.message.slice(0, at), item, e.message.slice(at + item.name.length)] : null
}
</script>

<template>
  <div v-if="events.length" class="log" aria-live="polite">
    <div v-for="(e, i) in events" :key="i" :class="['log-line', 'log-' + (KIND[e.type] ?? 'info')]" :style="{ animationDelay: Math.min(i, 30) * 35 + 'ms' }">
      <span v-if="typeof e.data.round === 'number'" class="r">R{{ e.data.round }}</span> <template v-if="parts(e)">{{ parts(e)![0] }}<ItemTag :item="parts(e)![1]" />{{ parts(e)![2] }}</template><template v-else>{{ e.message }}</template>
    </div>
  </div>
</template>
