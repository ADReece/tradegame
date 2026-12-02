<script setup lang="ts">
import { computed } from 'vue'
import Icon from './Icon.vue'
import ChangePops from './ChangePops.vue'
import { useChange } from '../change'
import { n } from '../format'

const props = defineProps<{
  cur: number
  max: number
  kind: string
  label?: string
  /** What the bar is showing (an enemy, a raid): no animation when it switches to another. */
  track?: unknown
  /** For experience: the level, so a level-up counts what was gained rather than the reset. */
  level?: number
}>()
const pct = computed(() => (props.max > 0 ? Math.max(0, Math.min(100, Math.round((props.cur / props.max) * 100))) : 0))

type Snap = { cur: number; max: number; track: unknown; level?: number }
const levelled = (a: Snap, b: Snap) => a.level !== undefined && b.level !== undefined && b.level > a.level
const { pops, flash, flashId } = useChange<Snap>(
  () => ({ cur: props.cur, max: props.max, track: props.track ?? props.label, level: props.level }),
  (a, b) => {
    if (a.track !== b.track) return null
    // One level up: what finished the old level plus what's into the new one.
    if (levelled(a, b)) return b.level! - a.level! === 1 ? a.max - a.cur + b.cur : null
    return b.cur - a.cur
  },
  (a, b) => (a.track === b.track && levelled(a, b) ? 'Level up!' : null),
)
</script>

<template>
  <div :class="['bar', `bar-${kind}`]" :title="label" role="meter" :aria-label="label" :aria-valuenow="cur" aria-valuemin="0" :aria-valuemax="max">
    <span class="bar-fill" :style="{ width: pct + '%' }"></span>
    <span class="bar-text"><Icon :name="kind" /> {{ n(cur) }} / {{ n(max) }}</span>
    <ChangePops :pops="pops" :flash="flash" :flash-id="flashId" />
  </div>
</template>
