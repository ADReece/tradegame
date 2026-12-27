// Shapes returned by the tradeGame API (/api/v1). Mirrors server/app/Http/Resources.

export interface Item {
  id: number
  key: string | null
  name: string
  /** Workshop upgrade level (0-15); atk/def/hp and effects include it. */
  plus: number
  /** Reforged suffix (null if none); atk/def/hp and effects include its bonuses. */
  suffix: ItemSuffix | null
  /** The name with its suffix, e.g. "Iron Sword of the Bear". */
  display_name: string
  /** Weapons, shields and armour can be reforged in the workshop. */
  reforgeable: boolean
  /** Pets only (null otherwise): level 1-20, experience toward the next, and how much that needs. Stats include the level. */
  pet_level?: number | null
  pet_xp?: number | null
  pet_xp_next?: number | null
  rarity: number
  rarity_name: string
  slot: number
  slot_name: string
  level_req: number
  requirement: 'atk' | 'def' | 'level'
  atk: number
  def: number
  hp: number
  /** Upgraded copies only: the stats at +0 (with any suffix), before the workshop bonus. */
  base?: { atk: number; def: number; hp: number } | null
  use_action: 'None' | 'Wear' | 'Consume' | 'Open'
  effects: Record<string, number>
  effect_lines: string[]
  /** Elixirs only: what drinking one gives, and for how many minutes. */
  buff?: { effects: Record<string, number>; minutes: number } | null
  description: string | null
  crate_tier: number | null
  source: string
  /** Silver the merchant pays for one, or null if it won't buy it. */
  sell_value: number | null
  /** Dust from salvaging one; null if it can't be salvaged. */
  salvage_dust?: number | null
}

/** A reforged suffix on one copy of an item, with what it adds on that item. */
export interface ItemSuffix {
  key: string
  name: string
  rarity: number
  rarity_name: string
  stats: Partial<Record<'atk' | 'def' | 'hp', number>>
  effects: Record<string, number>
  /** e.g. "+12 attack", "5% critical hit chance" */
  lines: string[]
}

/** A stack in your bags. Bound copies (starter pack) can be used but never sold. */
export interface InventoryRow {
  quantity: number
  /** Workshop upgrade level of these copies; upgraded copies are bound. */
  plus: number
  /** Pet level and pet experience of these copies (1 and 0 for anything but pets). */
  pet_level: number
  pet_xp: number
  /** Reforged suffix key of these copies ('' for none). */
  suffix: string
  bound: number
  tradeable: number
  item: Item
}

export type GearSlot = 'weapon' | 'shield' | 'armour' | 'pet' | 'trinket' | 'trinket2'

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
  /** Pity only counts once Legendaries can drop for you. */
  pity_active: boolean
  shield_until: string | null
  /** Away on an expedition until then (null when home): no hunting, raids, PvP or training, and safe from attack. */
  expedition_until: string | null
  /** Elixirs at work, soonest to wear off first. */
  buffs: Buff[]
  daily_available: boolean
  gear: Record<GearSlot, Item | null>
  effects: Record<string, number>
  effect_lines: string[]
  regen: { hp_per_minute: number; energy_per_minute: number; next_tick_at: string | null }
}

export interface Buff {
  item_id: number
  name: string
  rarity: number
  effect_lines: string[]
  ends_at: string
}

export interface LogEvent {
  type: string
  message: string
  data: Record<string, unknown>
}

export interface ActionResult {
  log: LogEvent[]
  /** The items the log mentions (loot, crates...), to show and link them. */
  log_items?: Item[]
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
  /** Away on an expedition: can't be attacked until they're back. */
  on_expedition?: boolean
  last_seen_at: string | null
  can_attack?: boolean
  reason?: string | null
  is_me?: boolean
  /** Position in the Blood Ranks list it came from. */
  rank?: number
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
  /** Buyout divided by quantity. */
  unit_buyout: number
  /** Consumables can be bought a few at a time. */
  splittable: boolean
  has_bids: boolean
  is_mine: boolean
  is_winning: boolean
  status: string
  ends_at: string
  created_at: string
}

/** One row of the grouped auction search: an item and what's on sale of it. */
export interface AuctionGroup {
  item: Item
  listings: number
  quantity: number
  lowest_unit_buyout: number
  lowest_buyout: number
  plus: { min: number; max: number }
  pet_level: { min: number; max: number }
  /** How many of the listings carry a reforged suffix. */
  reforged: number
  ends_first: string
}

export interface RaidTier { tier: number; name: string; min: number; max: number }

export interface Raid {
  id: number
  kind: 'world' | 'daily' | 'weekly'
  max_level: number | null
  label: string
  /** "Daily raid: Barrowdeep (levels 1–20)"; just the label for the world boss. */
  title: string
  tier: RaidTier | null
  /** Which boss is up (1-based), of how many; 1 of 1 for the world boss. */
  stage: number
  stage_count: number
  stages: { name: string; level: number; state: 'down' | 'up' | 'ahead' }[]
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
  /** Silver and experience you've earned so far from this raid's fallen bosses. */
  my_silver: number
  my_xp: number
  /** Your place by damage (null if you haven't struck). */
  my_rank: number | null
  /** What you took home when it fell (empty until then). */
  my_loot: { item: Item; quantity: number }[]
  leaderboard: { name: string; damage: number; hits: number; is_me: boolean }[]
  /** The live log: everyone's latest strikes, newest first. */
  feed: RaidStrike[]
}

export interface RaidStrike {
  id: number
  name: string | null
  boss: string | null
  damage: number
  crits: number
  taken: number
  dodged: boolean
  /** This strike brought the boss down. */
  felled: boolean
  at: string | null
}

/** One bout in a hunt encounter, for its live log. */
export interface EncounterStrike {
  id: number
  name: string | null
  outcome: 'win' | 'loss' | 'draw'
  rounds: number
  damage: number
  taken: number
  /** Others in the fight who struck alongside, and what they dealt. */
  allies: { name: string; damage: number }[]
  at: string | null
}

export interface ChatMessage {
  id: number
  from: string | null
  to: string | null
  system: boolean
  whisper: boolean
  /** Said in your guild's chat. */
  guild?: boolean
  text: string
  sent_at: string
  /** Items, creatures and players named in the text: each link's `text` shows as a hoverable link. */
  links?: ChatLink[]
  /** Older single links (the first item and player); prefer links. */
  item?: Item | null
  about?: string | null
  /** Silver and/or an item sent with a notification, to collect. */
  parcel?: Parcel | null
}

export interface Parcel {
  id: number
  silver: number
  item: Item | null
  quantity: number
  collected: boolean
}

export type ChatLink =
  | { type: 'item'; text: string; item: Item }
  | { type: 'enemy'; text: string; enemy: Enemy }
  | { type: 'player'; text: string; player: { name: string; level: number | null; is_bot: boolean } }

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

/** An enemy found while hunting. Its health carries over between fights. */
export interface EncounterFighter { name: string; level: number; hp: number; max_hp: number; damage: number; is_finder: boolean; is_you: boolean }
export interface Encounter {
  id: number
  enemy: Enemy
  hp: number
  max_hp: number
  fighters: EncounterFighter[]
  /** The live log: everyone's latest bouts, newest first. */
  feed: EncounterStrike[]
  is_public: boolean
  expires_at: string
  can_call_help: boolean
  odds: { win: number; loss: number; draw: number; average_rounds: number; simulations: number }
  energy: { win: number; loss: number; draw: number; flee: number }
  can_fight: boolean
  reason: string | null
}
/** A fight someone else is in that you can join. */
export interface EncounterSummary {
  id: number
  enemy: { id: number; name: string; level: number; rarity: number; rarity_name: string }
  hp: number
  max_hp: number
  finder: string | null
  fighters: string[]
  is_public: boolean
  status: string
  expires_at: string
  party?: boolean
}

export interface PartyMember { name: string; level: number; hp: number; max_hp: number; is_leader: boolean; is_you: boolean; online: boolean; fighting: { encounter_id: number; enemy: string; rarity: number; hp_pct: number } | null }
export interface PartyView {
  party: { id: number; leader: string; is_leader: boolean; max_size: number; share_offline_pct: number; share_online_pct: number; boon_pct: number; boon: { atk: number; def: number; hp: number }; members: PartyMember[]; invited: string[] } | null
  invites: { id: number; from: string; leader: string; members: number }[]
}

/** A live update for you (see PlayerNotice on the server). */
export interface Notice { type: string; data: Record<string, any> }

export type GuildRank = 'member' | 'officer' | 'leader'
export interface GuildMember { name: string; level: number; rank: GuildRank; is_you: boolean; online: boolean; tax_paid: number; joined_at: string | null }
export interface GuildWar { id: number; enemy: string; enemy_tag: string; declared_by_us: boolean; our_wins: number; their_wins: number; active: boolean; ends_at: string; result: 'won' | 'lost' | 'draw' | null; surrendered: boolean; spoils: number }
export interface GuildLogEntry { id: number; who: string | null; action: string; item: string | null; quantity: number; silver: number; at: string | null }
export interface Guild {
  id: number
  name: string
  tag: string
  leader: string | null
  your_rank: GuildRank
  bank_silver: number
  tax_pct: number
  max_tax_pct: number
  max_members: number
  storage_slots: number
  settings: { deposit_rank: GuildRank; withdraw_rank: GuildRank; bank_rank: GuildRank }
  can: { invite: boolean; manage: boolean; deposit: boolean; withdraw: boolean; bank: boolean }
  members: GuildMember[]
  invited: string[]
  storage: { id: number; quantity: number; item: Item }[]
  log: GuildLogEntry[]
  wars: GuildWar[]
  war: { hours: number; level_range: number; spoils_pct: number }
}
export interface GuildView {
  guild: Guild | null
  invites: { id: number; from: string | null; guild: string | null; tag: string | null; members: number }[]
  create_cost: number
  guilds: { name: string; tag: string; members: number; leader: string | null; is_yours: boolean; at_war: boolean }[]
}
