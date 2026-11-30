// Runs the real command handlers against a running tradeGame API.
//   TG_API=http://127.0.0.1:8000 TG_BOT_TOKEN=... TG_LINKED_DISCORD_ID=... npx vitest run
import { describe, expect, it } from 'vitest'
import { createApi } from './api.js'
import { byName, runButton } from './commands.js'
import { safely } from './respond.js'

const base = process.env.TG_API
const token = process.env.TG_BOT_TOKEN
const linked = process.env.TG_LINKED_DISCORD_ID
const run = (name: string, opts = {}, discordId = linked!) => safely(() => byName.get(name)!.run({ discordId, api: createApi(base!, token!) }, opts))
const complete = (name: string, value: string) => byName.get(name)!.autocomplete!({ discordId: linked!, api: createApi(base!, token!) }, { name: 'x', value }, {})

describe.skipIf(!base || !token || !linked)('bot against the live API', () => {
  it('profile shows the linked character', async () => {
    const r = await run('profile')
    expect(r.embeds?.[0].toJSON().title).toMatch(/^v2hero · level \d+$/)
  })
  it('unlinked users get the link button', async () => {
    const r = await run('profile', {}, '999999999999999999')
    expect(r.content).toContain('not linked')
    expect(r.components).toHaveLength(1)
  })
  it('hunting shows the enemy and odds first, then fights or flees', async () => {
    const r = await run('hunt')
    if (!r.embeds?.length) return expect(r.content).toMatch(/^⚠️ .*(tired|unconscious)/) // spent from earlier runs
    const embed = r.embeds[0].toJSON()
    expect(embed.title).toMatch(/^You found: /)
    expect(embed.description).toMatch(/\d+% win · \d+% loss/)
    const ids = r.components![0].toJSON().components.map((b: any) => b.custom_id)
    expect(ids).toEqual(['hunt:fight', 'hunt:flee'])
    const again = await run('hunt') // same enemy until you fight or flee
    expect(again.embeds![0].toJSON().title).toBe(embed.title)
    const fled = await safely(() => runButton({ discordId: linked!, api: createApi(base!, token!) }, 'hunt:flee'))
    expect(fled.content).toMatch(/^You slip away from the /)
    const next = await run('hunt')
    if (!next.embeds?.length) return
    const fought = await safely(() => runButton({ discordId: linked!, api: createApi(base!, token!) }, 'hunt:fight'))
    expect(fought.embeds?.[0].toJSON().title).toMatch(/^(Victory|Defeat|It escaped): /)
    expect(fought.components?.[0].toJSON().components[0]).toMatchObject({ custom_id: 'hunt' })
  })
  // The live tests share one account, so later runs may have used up its crates, keys and energy.
  it('opens a crate via autocomplete (or explains why not)', async () => {
    const crates = await complete('open', '')
    if (!crates.length) return
    const r = await run('open', { crate: crates[0].value, quantity: 2 })
    if (r.embeds?.length) expect(r.embeds[0].toJSON().title).toMatch(/^📦 Opened 2: best was /)
    else expect(r.content).toMatch(/^⚠️ .*(Cache Key|at most)/)
  })
  it('lists inventory with bound markers and the shop', async () => {
    expect((await run('inventory')).embeds?.[0].toJSON().title).toBe('Inventory')
    expect((await run('shop')).embeds?.[0].toJSON().fields?.[0].name).toBe('Gold shop')
  })
  it('raid status with strike buttons, and striking works', async () => {
    const r = await run('raid')
    const btn = r.components?.[0].toJSON().components[0] as { custom_id: string }
    expect(btn.custom_id).toMatch(/^strike:\d+$/)
    const s = await safely(() => runButton({ discordId: linked!, api: createApi(base!, token!) }, btn.custom_id))
    if (s.embeds?.length) expect(s.embeds[0].toJSON().title).toMatch(/damage to/)
    else expect(s.content).toMatch(/^⚠️ /) // e.g. out of energy
  })
  it('chat and whisper', async () => {
    expect((await run('chat', { message: 'hello from discord' })).content).toBe('Sent to world chat.')
    expect((await run('whisper', { player: 'v2rival', message: 'gg' })).content).toBe('Whispered **v2rival**: gg')
  })
  it('game rule errors come back as warnings', async () => {
    const r = await run('buy', { item: 'gold:key_cache:12' })
    expect(r.content).toBe('⚠️ You need 1,400 gold for that.')
  })
  it('attacking yourself shows why not, with no button', async () => {
    const r = await run('attack', { player: 'v2hero' })
    expect(r.embeds?.[0].toJSON().footer?.text).toBe('You cannot attack yourself.')
    expect(r.components).toHaveLength(0)
  })
  it('attack shows a comparison first, with an Attack button only when allowed', async () => {
    const r = await run('attack', { player: 'v2rival' })
    const embed = r.embeds?.[0].toJSON()
    expect(embed?.title).toBe('Attack v2rival?')
    expect(embed?.description).toMatch(/% win · \d+% loss · \d+% draw/)
    expect(embed?.fields?.map((f) => f.name)).toEqual(['You', 'v2rival', 'Combat (you / them)', 'Stakes'])
    expect(embed?.fields?.[2].value).toMatch(/^Hit chance: \d+% \/ \d+%\nDodge: \d+% \/ \d+%\nParry: \d+% \/ \d+%\nBlock: \d+% \/ \d+%$/)
    const btn = r.components?.[0]?.toJSON().components[0] as { custom_id?: string } | undefined
    if (btn) expect(btn.custom_id).toBe('attack:v2rival')
    else expect(embed?.footer?.text).toBeTruthy() // the reason they can't attack
  })
  it('sells to the merchant, with autocomplete showing sell values', async () => {
    const choices = await complete('sell', '')
    if (!choices.length) return
    expect(choices[0].name).toMatch(/silver each$/)
    const r = await run('sell', { item: choices[0].value, quantity: 1 })
    expect(r.content).toMatch(/^Sold \*\*.+\*\* ×1 for 🪙 [\d,]+\. You have/)
  })
  it('shows the gold exchange and places an order with a cancel button', async () => {
    const r = await run('gold', { side: 'buy', quantity: 1, price: 1 })
    expect(r.content).toMatch(/^Order placed: buy 🟡 1 gold at 🪙 1 each/)
    const ex = await run('exchange')
    expect(ex.embeds?.[0].toJSON().title).toBe('Gold exchange')
    const cancel = ex.components!.map((c) => c.toJSON().components[0] as any).find((b) => / @ 1$/.test(b.label))
    expect(cancel.custom_id).toMatch(/^order:cancel:\d+$/)
    const done = await safely(() => runButton({ discordId: linked!, api: createApi(base!, token!) }, cancel.custom_id))
    expect(done.content).toBe('Order cancelled and refunded.')
  })
  it('offers a trade and withdraws it', async () => {
    const r = await run('trade', { player: 'v2rival', want_silver: 1, note: 'bot test' })
    expect(r.content).toMatch(/^Offer sent to \*\*v2rival\*\*/)
    const id = (r.components![0].toJSON().components[0] as any).custom_id
    expect(id).toMatch(/^trade:cancel:\d+$/)
    const list = await run('trades')
    expect(list.embeds!.some((e) => e.toJSON().description === '“bot test”')).toBe(true)
    const done = await safely(() => runButton({ discordId: linked!, api: createApi(base!, token!) }, id))
    expect(done.content).toMatch(/^Offer withdrawn/)
  })
  it('inspects another player', async () => {
    const r = await run('inspect', { player: 'v2rival' })
    const e = r.embeds![0].toJSON()
    expect(e.title).toBe('v2rival')
    expect(e.description).toMatch(/^Level \*\*\d+\*\* · Blood rank \*\*#\d+\*\*/)
    expect(e.fields!.map((f) => f.name)).toEqual(expect.arrayContaining(['Stats', 'PvP', 'Equipment']))
  })
})
