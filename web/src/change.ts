import { onUnmounted, ref, watch } from 'vue'

export interface Pop { id: number; text: string; up: boolean }

let seq = 0

/**
 * Watches a number and, when it changes, briefly reports the change so a
 * display can flash green or red and float a "+12" / "-30" off it.
 *
 * `diff` turns the previous and next snapshot into the amount gained (or
 * null to stay quiet, e.g. when the display switches to a different thing).
 * Nothing plays for the first value, only for changes after it.
 */
export function useChange<T>(source: () => T, diff: (prev: T, next: T) => number | null, extra?: (prev: T, next: T) => string | null) {
  const pops = ref<Pop[]>([])
  const flash = ref<'up' | 'down' | null>(null)
  // Changes each time, so a keyed element restarts its animation.
  const flashId = ref(0)
  const timers = new Set<number>()
  const later = (ms: number, fn: () => void) => {
    const t = window.setTimeout(() => { timers.delete(t); fn() }, ms)
    timers.add(t)
  }

  const pop = (text: string, up: boolean) => {
    const id = ++seq
    // A few at a time is plenty; drop the oldest.
    pops.value = [...pops.value.slice(-2), { id, text, up }]
    later(1300, () => { pops.value = pops.value.filter((p) => p.id !== id) })
  }

  watch(source, (next, prev) => {
    if (prev === undefined || prev === null || next === undefined || next === null) return
    const d = diff(prev, next)
    const note = extra?.(prev, next) ?? null
    if (!d && !note) return
    const up = note !== null || (d ?? 0) > 0
    if (d) pop(`${d > 0 ? '+' : '−'}${Math.abs(d).toLocaleString('en-GB')}`, d > 0)
    if (note) pop(note, true)
    flash.value = up ? 'up' : 'down'
    flashId.value++
    const mine = flashId.value
    later(700, () => { if (flashId.value === mine) flash.value = null })
  })

  onUnmounted(() => timers.forEach((t) => clearTimeout(t)))

  return { pops, flash, flashId }
}
