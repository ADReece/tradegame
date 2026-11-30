// Shapes returned by the tradeGame API (/api/v1). Mirrors server/app/Http/Resources.

export interface Item {
  id: number
  key: string | null
  name: string
  rarity: number
  rarity_name: string
  slot: number
  slot_name: string
  level_req: number
  requirement: 'atk' | 'def' | 'level'
  atk: number
  def: number
  hp: number
  use_action: 'None' | 'Wear' | 'Consume' | 'Open'
  effects: Record<string, number>
  effect_lines: string[]
  description: string | null
  crate_tier: number | null
  source: string
  /** Silver the merchant pays for one, or null if it won't buy it. */
  sell_value: number | null
}

/** A stack in your bags. Bound copies (starter pack) can be used but never sold. */
export interface InventoryRow {
  quantity: number
  bound: number
  tradeable: number
  item: Item
}

export type GearSlot = 'weapon' | 'shield' | 'armour' | 'pet' | 'trinket'

export interface Character {
  id: number
  name: string
  level: number
  exp: number
  exp_to_next: number
  hp: number
  max_hp: number
  energy: number
  max_energy: number
  atk: number
  def: number
  base: { atk: number; def: number; max_hp: number; max_energy: number }
  silver: number
  gold: number
  dust: number
  rating: number
  crate_pity: number
  pity_max: number
  shield_until: string | null
  daily_available: boolean
  gear: Record<GearSlot, Item | null>
  effects: Record<string, number>
  effect_lines: string[]
  regen: { hp_per_minute: number; energy_per_minute: number; next_tick_at: string | null }
}

export interface LogEvent {
  type: string
  message: string
  data: Record<string, unknown>
}

export interface ActionResult {
  log: LogEvent[]
  character: Character
}

export interface Enemy {
  id: number
  name: string
  level: number
  rarity: number
  rarity_name: string
  zone: string
  hp: number
  atk: number
  def: number
  xp: number
  is_boss: boolean
}

export interface Player {
  id: number
  name: string
  level: number
  rating: number
  is_bot: boolean
  shielded: boolean
  shield_until: string | null
  last_seen_at: string | null
  can_attack?: boolean
  reason?: string | null
  is_me?: boolean
}

export interface Auction {
  id: number
  item: Item
  quantity: number
  seller: string
  starting_bid: number
  current_bid: number | null
  minimum_bid: number
  buyout: number
  has_bids: boolean
  is_mine: boolean
  is_winning: boolean
  status: string
  ends_at: string
  created_at: string
}

export interface Raid {
  id: number
  kind: 'world' | 'daily' | 'weekly'
  label: string
  boss: Enemy
  hp: number
  max_hp: number
  status: string
  starts_at: string
  ends_at: string
  ended_at: string | null
  participants: number
  my_damage: number
  my_hits: number
  leaderboard: { name: string; damage: number; hits: number; is_me: boolean }[]
}

export interface ChatMessage {
  id: number
  from: string | null
  to: string | null
  system: boolean
  whisper: boolean
  text: string
  sent_at: string
  /** Announcements can link an item and a player; their names in text become clickable. */
  item?: Item | null
  about?: string | null
}

export interface TradeLine { item: Item; quantity: number }

export interface TradeOffer {
  id: number
  from: string
  to: string
  incoming: boolean
  give: { items: TradeLine[]; silver: number }
  want: { items: TradeLine[]; silver: number }
  note: string | null
  status: 'pending' | 'accepted' | 'declined' | 'cancelled' | 'expired'
  expires_at: string
  created_at: string
  resolved_at: string | null
}

export interface Paginated<T> {
  data: T[]
  meta: { current_page: number; last_page: number; total: number; per_page: number }
}
