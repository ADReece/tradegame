// Shared helpers for the admin balance editor and simulator.
export type BalanceValue = number | number[] | Record<string, number>
export interface BalanceField { path: string; label: string; hint: string; type: 'number' | 'map' | 'list'; min: number; max: number }
export interface BalanceGroup { key: string; label: string; fields: BalanceField[] }
export interface BalanceVersionRow { id: number; note: string | null; by: string | null; published_at: string; changes: number; live: boolean }
export interface BalanceData {
  groups: BalanceGroup[]
  rarities: Record<string, string>
  defaults: Record<string, BalanceValue>
  live: Record<string, BalanceValue>
  live_id: number | null
  draft: Record<string, BalanceValue> | null
  draft_updated_at: string | null
  versions: BalanceVersionRow[]
}

const RARITY_KEYED_EXCEPT = new Set(['workshop.success', 'workshop.gold_per_level', 'gold_drops'])

/** How to label one entry of a map or list setting. */
export function entryLabel(path: string, key: string, rarities: Record<string, string>): string {
  if (path === 'workshop.success') return '+' + key
  if (path === 'workshop.gold_per_level') return 'up to +' + key
  if (path === 'gold_drops') return key + ' gold'
  if (/^\d+$/.test(key) && rarities[key] && !RARITY_KEYED_EXCEPT.has(path) && path !== 'gear_tier_levels' && path !== 'hunt_combat.variance') return rarities[key]
  if (path === 'gear_tier_levels') return 'Tier ' + (Number(key) + 1)
  if (path === 'hunt_combat.variance') return Number(key) === 0 ? 'Lowest' : 'Highest'
  return key.replace(/_/g, ' ')
}

export const same = (a: BalanceValue | undefined, b: BalanceValue | undefined) => JSON.stringify(a) === JSON.stringify(b)

/** Entries of a map or list in display order: rarity maps are keyed 1..6, others keep their own order. */
export function entries(v: BalanceValue): [string, number][] {
  return typeof v === 'number' ? [] : Object.entries(v).map(([k, x]) => [k, x as number])
}
