// The world boss and raid events, kept live on whichever page shows them.
import { onMounted, onUnmounted, ref } from 'vue'
import { get } from './api/client'
import { realtime } from './realtime'
import type { Raid } from './api/types'

export interface RaidOverview {
  world: Raid | null
  events: Raid[]
  next: { kind: string; label: string; starts_at: string } | null
  last: Raid | null
  schedule: { timezone: string }
  energy_cost: number
}
interface RaidUpdate { raidId: number; hp: number; status: string; participants: number }

export function useRaids() {
  const data = ref<RaidOverview | null>(null)
  const now = ref(Date.now())
  let ticker: number | undefined
  let poller: number | undefined

  const load = async () => (data.value = await get<RaidOverview>('/raids'))
  function patch(e: RaidUpdate) {
    for (const r of [data.value?.world, ...(data.value?.events ?? [])]) if (r && r.id === e.raidId) Object.assign(r, { hp: e.hp, status: e.status, participants: e.participants })
    // A boss fell, escaped or appeared: fetch the new picture.
    if (e.status !== 'active' || ![data.value?.world?.id, ...(data.value?.events ?? []).map((r) => r.id)].includes(e.raidId)) load()
  }
  onMounted(() => {
    load()
    ticker = window.setInterval(() => (now.value = Date.now()), 1000)
    const echo = realtime()
    if (echo) echo.channel('raids').listen('.raid.updated', patch)
    else poller = window.setInterval(load, 10000) // no websockets: refresh boss health every 10s
  })
  onUnmounted(() => {
    clearInterval(ticker)
    clearInterval(poller)
    // Stop only our listener: the menu listens on the same channel for its boss icons.
    realtime()?.channel('raids').stopListening('.raid.updated', patch)
  })

  return { data, now, load }
}
