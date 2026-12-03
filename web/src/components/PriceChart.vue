<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { n } from '../format'

// A candlestick price chart with volume bars, a last-price line and a hover readout.
export interface Candle { t: number; o: number; h: number; l: number; c: number; v: number }
const props = defineProps<{ candles: Candle[]; seconds: number; last?: number | null }>()

const box = ref<HTMLElement | null>(null)
const width = ref(640)
const H = 300
const PAD = { top: 12, right: 58, bottom: 22, left: 6 }
const VOL_H = 54
let ro: ResizeObserver | undefined
onMounted(() => {
  ro = new ResizeObserver(([e]) => (width.value = Math.max(280, Math.round(e.contentRect.width))))
  if (box.value) ro.observe(box.value)
})
onUnmounted(() => ro?.disconnect())

const plotW = computed(() => width.value - PAD.left - PAD.right)
const priceH = H - PAD.top - PAD.bottom - VOL_H - 8
const range = computed(() => {
  const cs = props.candles
  if (!cs.length) return { lo: 0, hi: 1, vmax: 1 }
  let lo = Math.min(...cs.map((c) => c.l))
  let hi = Math.max(...cs.map((c) => c.h))
  if (props.last) { lo = Math.min(lo, props.last); hi = Math.max(hi, props.last) }
  const pad = Math.max(1, (hi - lo) * 0.08)
  return { lo: lo - pad, hi: hi + pad, vmax: Math.max(1, ...cs.map((c) => c.v)) }
})
const step = computed(() => plotW.value / Math.max(1, props.candles.length))
const x = (i: number) => PAD.left + step.value * (i + 0.5)
const y = (p: number) => PAD.top + (1 - (p - range.value.lo) / (range.value.hi - range.value.lo)) * priceH
const volTop = H - PAD.bottom - VOL_H
const vy = (v: number) => volTop + VOL_H - (v / range.value.vmax) * VOL_H
const body = computed(() => Math.max(1, Math.min(14, step.value * 0.66)))

/** About five round price levels for the gridlines. */
const ticks = computed(() => {
  const { lo, hi } = range.value
  const raw = (hi - lo) / 5
  const mag = 10 ** Math.floor(Math.log10(Math.max(raw, 1)))
  const s = [1, 2, 5, 10].map((m) => m * mag).find((m) => m >= raw) ?? raw
  const out: number[] = []
  for (let p = Math.ceil(lo / s) * s; p <= hi; p += s) out.push(p)
  return out
})
const label = (t: number) => {
  const d = new Date(t * 1000)
  return props.seconds >= 86400 ? d.toLocaleDateString('en-GB', { day: 'numeric', month: 'short' }) : d.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' })
}
const timeTicks = computed(() => {
  const every = Math.max(1, Math.ceil(props.candles.length / Math.max(2, Math.floor(plotW.value / 90))))
  return props.candles.map((c, i) => ({ i, t: c.t })).filter(({ i }) => (props.candles.length - 1 - i) % every === 0)
})

const hover = ref<number | null>(null)
function move(e: PointerEvent) {
  const r = (e.currentTarget as SVGElement).getBoundingClientRect()
  const i = Math.floor((e.clientX - r.left - PAD.left) / step.value)
  hover.value = i >= 0 && i < props.candles.length ? i : null
}
const shown = computed(() => (hover.value !== null ? props.candles[hover.value] : props.candles[props.candles.length - 1]))
const up = (c: Candle) => c.c >= c.o
</script>

<template>
  <div ref="box" class="pchart">
    <div v-if="shown" class="pchart-ohlc small">
      <span class="muted">{{ hover !== null ? label(shown.t) : 'Now' }}</span>
      <span>O <b>{{ n(shown.o) }}</b></span><span>H <b>{{ n(shown.h) }}</b></span><span>L <b>{{ n(shown.l) }}</b></span>
      <span>C <b :class="up(shown) ? 'up' : 'down'">{{ n(shown.c) }}</b></span><span>Vol <b>{{ n(shown.v) }}</b></span>
    </div>
    <svg v-if="candles.length" :viewBox="`0 0 ${width} ${H}`" :width="width" :height="H" role="img" aria-label="Gold price chart" @pointermove="move" @pointerleave="hover = null">
      <g class="pchart-grid">
        <template v-for="p in ticks" :key="p">
          <line :x1="PAD.left" :x2="width - PAD.right" :y1="y(p)" :y2="y(p)" />
          <text :x="width - PAD.right + 6" :y="y(p) + 4">{{ n(p) }}</text>
        </template>
        <text v-for="tt in timeTicks" :key="tt.t" class="pchart-time" :x="x(tt.i)" :y="H - 6" text-anchor="middle">{{ label(tt.t) }}</text>
      </g>
      <g v-for="(c, i) in candles" :key="c.t" :class="['pchart-c', c.v ? (up(c) ? 'up' : 'down') : 'flat', { hot: hover === i }]">
        <rect class="vol" :x="x(i) - body / 2" :y="vy(c.v)" :width="body" :height="volTop + VOL_H - vy(c.v)" />
        <line class="wick" :x1="x(i)" :x2="x(i)" :y1="y(c.h)" :y2="y(c.l)" />
        <rect class="body" :x="x(i) - body / 2" :y="y(Math.max(c.o, c.c))" :width="body" :height="Math.max(1, Math.abs(y(c.o) - y(c.c)))" />
      </g>
      <g v-if="last" class="pchart-last">
        <line :x1="PAD.left" :x2="width - PAD.right" :y1="y(last)" :y2="y(last)" />
        <rect :x="width - PAD.right + 2" :y="y(last) - 9" :width="PAD.right - 4" height="18" rx="4" />
        <text :x="width - PAD.right + 6" :y="y(last) + 4">{{ n(last) }}</text>
      </g>
      <line v-if="hover !== null" class="pchart-cross" :x1="x(hover)" :x2="x(hover)" :y1="PAD.top" :y2="H - PAD.bottom" />
    </svg>
    <p v-else class="muted small pchart-empty">No trades yet. The chart starts with the first one.</p>
  </div>
</template>
