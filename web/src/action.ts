import { ref } from 'vue'
import { useFlash } from './stores/flash'
import { useSession } from './stores/session'

/**
 * Runs a game action: one at a time, errors shown as a notice, and the
 * returned character pushed into the session so the header stays current.
 */
export function useAction() {
  const busy = ref(false)
  const flash = useFlash()
  const session = useSession()

  async function run<T extends object>(fn: () => Promise<T>): Promise<T | null> {
    if (busy.value) return null
    busy.value = true
    try {
      return session.apply(await fn())
    } catch (e) {
      flash.error(e)
      return null
    } finally {
      busy.value = false
    }
  }

  return { busy, run }
}
