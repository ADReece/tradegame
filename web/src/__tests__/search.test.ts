import { afterEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'
import SearchPalette from '../components/SearchPalette.vue'
import { matchPages } from '../nav'

describe('search', () => {
  afterEach(() => { document.body.innerHTML = ''; vi.restoreAllMocks() })

  it('matches pages by name or extra words, hiding admin pages from players', () => {
    expect(matchPages('blood').map((p) => p.label)).toEqual(['Blood Ranks'])
    expect(matchPages('inventory').map((p) => p.label)).toEqual(['Bags'])
    expect(matchPages('admin')).toEqual([])
    expect(matchPages('admin', true).map((p) => p.to)).toEqual(['/admin'])
    expect(matchPages('  ')).toEqual([])
  })

  it('opens on "/" unless you are typing, and shows grouped results', async () => {
    setActivePinia(createPinia())
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:p(.*)*', component: { template: '<div />' } }] })
    vi.spyOn(globalThis, 'fetch').mockResolvedValue(new Response(JSON.stringify({
      players: [{ id: 2, name: 'Huntress', level: 9, rating: 512, is_bot: false, shielded: false, shield_until: null, last_seen_at: null, is_me: false }],
      items: [], enemies: [{ id: 5, name: 'Hunting Wolf', level: 3, rarity: 1, rarity_name: 'Common', zone: 'Forest', hp: 10, atk: 2, def: 1, xp: 5, is_boss: false }],
    }), { status: 200, headers: { 'Content-Type': 'application/json' } }))
    const w = mount(SearchPalette, { global: { plugins: [router] }, attachTo: document.body })

    const field = document.createElement('input')
    document.body.appendChild(field)
    field.dispatchEvent(new KeyboardEvent('keydown', { key: '/', bubbles: true }))
    await w.vm.$nextTick()
    expect(document.querySelector('.search-palette')).toBeNull()

    document.body.dispatchEvent(new KeyboardEvent('keydown', { key: '/', bubbles: true }))
    await w.vm.$nextTick()
    const input = document.querySelector<HTMLInputElement>('.search-palette input')!
    expect(input).not.toBeNull()
    input.value = 'hunt'
    input.dispatchEvent(new Event('input'))
    await new Promise((r) => setTimeout(r, 260))
    await w.vm.$nextTick()
    expect([...document.querySelectorAll('.sp-group')].map((g) => g.textContent)).toEqual(['Pages', 'Players', 'Creatures'])
    expect(document.querySelector('.sp-hit.active')?.textContent).toContain('Hunt')

    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowUp' }))
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }))
    await new Promise((r) => setTimeout(r, 0))
    expect(router.currentRoute.value.fullPath).toBe('/bestiary?enemy=5')
    expect(document.querySelector('.search-palette')).toBeNull()
    w.unmount()
  })
})
