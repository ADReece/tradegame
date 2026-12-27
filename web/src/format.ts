import type { Item } from './api/types'

export const n = (v: number | null | undefined) => (v ?? 0).toLocaleString('en-GB')

export const rarityClass = (r: number) => 'r' + Math.max(0, Math.min(6, r))

const GLYPHS: Record<number, string> = { 1: 'sword', 2: 'shield', 3: 'armour', 4: 'pet', 5: 'potion', 6: 'trinket', 7: 'crate', 8: 'key', 10: 'herb' }
export const glyph = (item: Pick<Item, 'slot'>) => GLYPHS[item.slot] ?? 'trinket'

/** "3h 12m", "45s", "now". */
export function timeUntil(iso: string | null | undefined, now = Date.now()): string {
  if (!iso) return ''
  let s = Math.floor((new Date(iso).getTime() - now) / 1000)
  if (s <= 0) return 'now'
  const d = Math.floor(s / 86400)
  const h = Math.floor((s % 86400) / 3600)
  const m = Math.floor((s % 3600) / 60)
  s %= 60
  if (d) return `${d}d ${h}h`
  if (h) return `${h}h ${m}m`
  if (m) return `${m}m ${s}s`
  return `${s}s`
}

export function timeAgo(iso: string | null | undefined): string {
  if (!iso) return ''
  const s = Math.floor((Date.now() - new Date(iso).getTime()) / 1000)
  if (s < 60) return 'just now'
  if (s < 3600) return `${Math.floor(s / 60)}m ago`
  if (s < 86400) return `${Math.floor(s / 3600)}h ago`
  return `${Math.floor(s / 86400)}d ago`
}

/** Clock time in the viewer's zone, e.g. "Sat 21:00". */
export const clock = (iso: string) => new Date(iso).toLocaleString('en-GB', { weekday: 'short', hour: '2-digit', minute: '2-digit' })

/** Where gear is worn, in display order (two trinkets). */
export const GEAR_SLOTS = ['weapon', 'shield', 'armour', 'pet', 'trinket', 'trinket2'] as const
export const slotLabel = (s: string) => (s === 'trinket2' ? 'Trinket 2' : s[0].toUpperCase() + s.slice(1))

export const statLabel: Record<string, string> = { atk: 'attack', def: 'defence', level: 'level' }

type SuffixRef = string | { key: string } | null | undefined
/** A copy's suffix key ('' for none), from an item's suffix object or a row's key. */
export const suffixKey = (s: SuffixRef) => (typeof s === 'string' ? s : s?.key ?? '')

/** Identifies one kind of copy of an item: its + level, reforged suffix and, for pets, pet level and experience. */
export const copyKey = (i: { id: number; plus: number; pet_level?: number | null; pet_xp?: number | null; suffix?: SuffixRef }) => `${i.id}:${i.plus ?? 0}:${i.pet_level ?? 1}:${i.pet_xp ?? 0}:${suffixKey(i.suffix)}`
/** The fields that name a copy in API requests (suffix: null for a plain copy). */
export const copyFields = (i: { plus: number; pet_level?: number | null; pet_xp?: number | null; suffix?: SuffixRef }) => ({ plus: i.plus ?? 0, pet_level: i.pet_level ?? 1, pet_xp: i.pet_xp ?? 0, suffix: suffixKey(i.suffix) || null })
export const parseCopyKey = (k: string) => {
  const parts = k.split(':')
  const [item_id, plus, pet_level, pet_xp] = parts.slice(0, 4).map(Number)
  return { item_id, plus: plus || 0, pet_level: pet_level || 1, pet_xp: pet_xp || 0, suffix: parts[4] || null }
}
/** "Lost Puppy +2 (Lv 5)", "Iron Sword of the Bear +3" */
export const copyName = (i: { name: string; display_name?: string; plus: number; pet_level?: number | null }) => (i.display_name ?? i.name) + (i.plus ? ` +${i.plus}` : '') + ((i.pet_level ?? 1) > 1 ? ` (Lv ${i.pet_level})` : '')
