// Turns a handler's result (or error) into a Discord reply. Kept separate from
// index.ts so it can be tested.
import { ActionRowBuilder, ButtonBuilder, ButtonStyle } from 'discord.js'
import { GameError } from './api.js'
import type { Reply } from './commands.js'

export async function safely(run: () => Promise<Reply>): Promise<Reply> {
  try {
    return await run()
  } catch (e) {
    if (e instanceof GameError) {
      if (e.notLinked) {
        return {
          content: 'Your Discord account is not linked to a tradeGame character yet. Log in with Discord on the website once and you are set:',
          components: [new ActionRowBuilder<ButtonBuilder>().addComponents(new ButtonBuilder().setLabel('Link my account').setStyle(ButtonStyle.Link).setURL(e.linkUrl!))],
          ephemeral: true,
        }
      }
      return { content: `⚠️ ${e.message}`, ephemeral: true }
    }
    console.error(e)
    return { content: 'Something went wrong talking to the game. Try again in a moment.', ephemeral: true }
  }
}
