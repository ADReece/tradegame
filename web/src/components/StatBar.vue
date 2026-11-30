<script setup lang="ts">
import { computed } from 'vue'
import Icon from './Icon.vue'
import { n } from '../format'

const props = defineProps<{ cur: number; max: number; kind: string; label?: string }>()
const pct = computed(() => (props.max > 0 ? Math.max(0, Math.min(100, Math.round((props.cur / props.max) * 100))) : 0))
</script>

<template>
  <div :class="['bar', `bar-${kind}`]" :title="label" role="meter" :aria-label="label" :aria-valuenow="cur" aria-valuemin="0" :aria-valuemax="max">
    <span class="bar-fill" :style="{ width: pct + '%' }"></span>
    <span class="bar-text"><Icon :name="kind" /> {{ n(cur) }} / {{ n(max) }}</span>
  </div>
</template>
