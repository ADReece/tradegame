// The world boss and raid events, kept live on whichever page shows them.
import { onMounted, onUnmounted, ref } from 'vue'
import { get } from './api/client'
import { realtime } from './realtime'
import type { Item, Raid, RaidStrike, RaidTier } from './api/types'

export interface RaidOverview {
  world: Raid | null
  events: Raid[]
  next: { kind: string; label: string; starts_at: string } | null
  last: Raid | null
  /** The last world boss you fought, for a day after it fell or left. */
  last_world: Raid | null
  /** The last raid event you fought, for a day after it ended. */
  last_raid: Raid | null
  schedule: { timezone: string }
  energy_cost: number
  /** Your raid tier: its bosses per raid and the gear its raids hand out. */
  tier: RaidTier & {
    bosses: { daily: number; weekly: number }
    loot: { epics: Item[]; legendary: Item[]; weekly: Item[]; legendary_pct: number; weekly_legendary_pct: number; epic_min_share_pct: number }
  }
}
interface RaidUpdate { raidId: number; hp: number; maxHp: number; status: string; participants: number; stage?: number }
interface RaidStruck { raidId: number; entry: RaidStrike }
/** Strikes kept in each raid's live log. */
const FEED = 30

export function useRaids() {
  const data = ref<RaidOverview | null>(null)
  const now = ref(Date.now())
  let ticker: number | undefined
  let poller: number | undefined

  const load = async () => (data.value = await get<RaidOverview>('/raids'))
  function patch(e: RaidUpdate) {
    let moved = false
    for (const r of [data.value?.world, ...(data.value?.events ?? [])]) {
      if (!r || r.id !== e.raidId) continue
      moved = !!e.stage && e.stage !== r.stage
      Object.assign(r, { hp: e.hp, max_hp: e.maxHp ?? r.max_hp, status: e.status, participants: e.participants })
    }
    // A boss fell (the next one stepped up), escaped or appeared: fetch the new picture.
    if (moved || e.status !== 'active' || ![data.value?.world?.id, ...(data.value?.events ?? []).map((r) => r.id)].includes(e.raidId)) load()
  }
  // Someone struck: their line goes to the top of that raid's live log.
  function struck(e: RaidStruck) {
    for (const r of [data.value?.world, ...(data.value?.events ?? [])]) {
      if (!r || r.id !== e.raidId || r.feed.some((s) => s.id === e.entry.id)) continue
      r.feed = [e.entry, ...r.feed].slice(0, FEED)
    }
  }
  onMounted(() => {
    load()
    ticker = window.setInterval(() => (now.value = Date.now()), 1000)
    const echo = realtime()
    if (echo) echo.channel('raids').listen('.raid.updated', patch).listen('.raid.struck', struck)
    else poller = window.setInterval(load, 10000) // no websockets: refresh boss health every 10s
  })
  onUnmounted(() => {
    clearInterval(ticker)
    clearInterval(poller)
    // Stop only our listener: the menu listens on the same channel for its boss icons.
    realtime()?.channel('raids').stopListening('.raid.updated', patch).stopListening('.raid.struck', struck)
  })

  return { data, now, load }
}
