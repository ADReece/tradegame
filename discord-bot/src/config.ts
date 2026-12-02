// Settings from the environment. See .env.example.
function need(name: string): string {
  const v = process.env[name]
  if (!v) throw new Error(`Missing environment variable ${name}`)
  return v
}

export const config = {
  discordToken: () => need('DISCORD_TOKEN'),
  appId: () => need('DISCORD_APP_ID'),
  guildId: process.env.DISCORD_GUILD_ID || null,
  apiUrl: (process.env.TRADEGAME_API_URL || 'http://127.0.0.1:8000').replace(/\/$/, ''),
  apiToken: () => need('TRADEGAME_API_TOKEN'),
  webUrl: (process.env.TRADEGAME_WEB_URL || process.env.TRADEGAME_API_URL || '').replace(/\/$/, ''),
  /** Legacy: one channel for world chat and raids. On start it becomes that server's /setup choice. */
  relayChannelId: process.env.DISCORD_RELAY_CHANNEL_ID || null,
  reverb: {
    key: process.env.REVERB_APP_KEY || '',
    host: process.env.REVERB_HOST || '127.0.0.1',
    port: Number(process.env.REVERB_PORT || 8080),
    tls: (process.env.REVERB_SCHEME || 'http') === 'https',
  },
}
