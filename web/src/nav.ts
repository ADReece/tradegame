// The game's pages, as the side menu lists them. The "/" search matches them too.
import { ref } from 'vue'

/** Key on the current page: bump it to reopen the page, so it reads a new path, query or hash afresh. */
export const viewKey = ref(0)

// Grouped by what you're doing; shops, reference and account at the bottom.
// (Home is the logo.) Your bags are on the Character page.
export const navSections = [
  { title: 'Fight', links: [['/hunt', 'Hunt', 'sword'], ['/raids', 'Raids', 'boss'], ['/ranks', 'Blood Ranks', 'skull']] },
  { title: 'Character', links: [['/character', 'Character', 'user'], ['/party', 'Party', 'user'], ['/guild', 'Guild', 'shield'], ['/pets', 'Pets', 'pet'], ['/expedition', 'Expedition', 'compass'], ['/alchemy', 'Alchemy', 'herb'], ['/training', 'Training', 'atk'], ['/workshop', 'Workshop', 'armour']] },
  { title: 'Trading', links: [['/merchant', 'Merchant', 'potion'], ['/auctions', 'Auctions', 'gavel'], ['/trades', 'Trades', 'bag']] },
] as const
export const navBottom = [['/shop', 'Shop', 'gold'], ['/bestiary', 'Bestiary', 'book']] as const

export interface Page { to: string; label: string; icon: string; words?: string; admin?: boolean }

/** Every page you can jump to from the search, with extra words it answers to. */
export const searchPages: Page[] = [
  { to: '/', label: 'Home', icon: 'home' },
  ...navSections.flatMap((s) => s.links.map(([to, label, icon]) => ({ to, label, icon }))),
  ...navBottom.map(([to, label, icon]) => ({ to, label, icon })),
  { to: '/character#bags', label: 'Bags', icon: 'bag', words: 'inventory items' },
  { to: '/character?tab=crates#bags', label: 'Crates', icon: 'crate', words: 'open forge' },
  { to: '/shop?tab=exchange', label: 'Exchange', icon: 'gold', words: 'gold silver market orders' },
  { to: '/auctions/sell', label: 'Sell at auction', icon: 'gavel', words: 'auction list' },
  { to: '/ranks', label: 'Attack log', icon: 'skull', words: 'pvp fights' },
  { to: '/alchemy', label: 'Brew elixirs', icon: 'herb', words: 'alchemy potions herbs reagents buffs' },
  { to: '/expedition', label: 'Go on an expedition', icon: 'compass', words: 'travel away offline safe shield herbs' },
  { to: '/settings', label: 'Settings', icon: 'user', words: 'account discord tokens' },
  { to: '/admin', label: 'Admin', icon: 'rating', admin: true },
]

/** Pages whose name (or extra words) contain every word typed. */
export function matchPages(q: string, admin = false): Page[] {
  const words = q.toLowerCase().split(/\s+/).filter(Boolean)
  if (!words.length) return []
  return searchPages.filter((p) => (admin || !p.admin) && words.every((w) => `${p.label} ${p.words ?? ''}`.toLowerCase().includes(w))).slice(0, 5)
}
