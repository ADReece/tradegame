import { describe, expect, it } from 'vitest'
import { nextTick } from 'vue'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import DeathOverlay from '../components/DeathOverlay.vue'
import { useSession } from '../stores/session'

describe('death overlay', () => {
  it('plays when health drops to 0, not when you are already at 0, and a click skips it', async () => {
    setActivePinia(createPinia())
    const session = useSession()
    session.character = { id: 1, hp: 0 } as any
    const w = mount(DeathOverlay, { attachTo: document.body })
    await nextTick()
    expect(document.querySelector('.death')).toBeNull() // loaded while already down

    session.character = { id: 1, hp: 40 } as any
    await nextTick()
    session.character = { id: 1, hp: 0 } as any
    await nextTick()
    expect(document.querySelector('.death')?.textContent).toContain('You have fallen')

    ;(document.querySelector('.death') as HTMLElement).click()
    await nextTick()
    expect(document.querySelector('.death')).toBeNull()

    // Switching to another character at 0 HP isn't a death.
    session.character = { id: 2, hp: 0 } as any
    await nextTick()
    expect(document.querySelector('.death')).toBeNull()
    w.unmount()
  })
})
