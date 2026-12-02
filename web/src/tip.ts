// Placement for hover tooltips on inline links (items, creatures, players).
// floating: fixed to the window, for scrolling boxes like chat that would clip it.
import { ref } from 'vue'

export function useTip(floating: () => boolean | undefined) {
  const el = ref<HTMLElement>()
  const open = ref(false)
  const flip = ref(false)
  const left = ref(false)
  const tipStyle = ref<Record<string, string>>({})
  function place() {
    const r = el.value?.getBoundingClientRect()
    if (!r) return
    flip.value = r.top < 220
    left.value = r.left + 260 > window.innerWidth
    if (floating()) {
      const x = Math.max(8, Math.min(r.left, window.innerWidth - 258)) + 'px'
      tipStyle.value = r.top > 240 ? { position: 'fixed', left: x, right: 'auto', top: 'auto', bottom: window.innerHeight - r.top + 6 + 'px' } : { position: 'fixed', left: x, right: 'auto', top: r.bottom + 6 + 'px', bottom: 'auto' }
    }
  }
  return { el, open, flip, left, tipStyle, place }
}
