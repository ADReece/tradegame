<script setup lang="ts">
// A small line chart for admin trends: one or two series over time.
import { computed } from 'vue'
import { n } from '../format'

const props = defineProps<{ labels: string[]; series: { name: string; values: (number | null)[]; color: string }[]; height?: number }>()
const W = 600
const H = computed(() => props.height ?? 160)
const pad = { l: 56, r: 10, t: 10, b: 22 }
const max = computed(() => Math.max(1, ...props.series.flatMap((s) => s.values.filter((v): v is number => v !== null))))
const x = (i: number) => pad.l + (props.labels.length < 2 ? 0 : (i * (W - pad.l - pad.r)) / (props.labels.length - 1))
const y = (v: number) => pad.t + (H.value - pad.t - pad.b) * (1 - v / max.value)
const path = (vals: (number | null)[]) => vals.map((v, i) => (v === null ? '' : `${i && vals[i - 1] !== null ? 'L' : 'M'}${x(i).toFixed(1)},${y(v).toFixed(1)}`)).join('')
const ticks = computed(() => [0, 0.5, 1].map((f) => Math.round(max.value * f)))
const xLabels = computed(() => {
  const L = props.labels
  return L.length <= 1 ? L.map((l, i) => [i, l] as const) : [0, Math.floor((L.length - 1) / 2), L.length - 1].map((i) => [i, L[i]] as const)
})
</script>

<template>
  <figure class="trend">
    <svg :viewBox="`0 0 ${W} ${H}`" role="img" :aria-label="series.map((s) => s.name).join(' and ')">
      <g class="trend-grid">
        <line v-for="t in ticks" :key="t" :x1="pad.l" :x2="W - pad.r" :y1="y(t)" :y2="y(t)" />
        <text v-for="t in ticks" :key="'t' + t" :x="pad.l - 6" :y="y(t) + 4" text-anchor="end">{{ n(t) }}</text>
        <text v-for="[i, l] in xLabels" :key="'x' + i" :x="x(i)" :y="H - 4" :text-anchor="i === 0 ? 'start' : i === labels.length - 1 ? 'end' : 'middle'">{{ l }}</text>
      </g>
      <path v-for="s in series" :key="s.name" :d="path(s.values)" :stroke="s.color" fill="none" stroke-width="2" stroke-linejoin="round" />
      <template v-for="s in series" :key="'p' + s.name"><circle v-if="labels.length === 1 && s.values[0] !== null" :cx="x(0)" :cy="y(s.values[0]!)" r="3" :fill="s.color" /></template>
    </svg>
    <figcaption class="trend-key"><span v-for="s in series" :key="s.name"><i :style="{ background: s.color }" />{{ s.name }}</span></figcaption>
  </figure>
</template>
