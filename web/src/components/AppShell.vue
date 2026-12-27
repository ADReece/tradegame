<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { RouterLink, RouterView, useRoute } from 'vue-router'
import Icon from './Icon.vue'
import Sigil from './Sigil.vue'
import StatBar from './StatBar.vue'
import WalletAmount from './WalletAmount.vue'
import ChatDock from './ChatDock.vue'
import PlayerMenu from './PlayerMenu.vue'
import AttackAlert from './AttackAlert.vue'
import DeathOverlay from './DeathOverlay.vue'
import LootOverlay from './LootOverlay.vue'
import ConfirmDialog from './ConfirmDialog.vue'
import NotificationBell from './NotificationBell.vue'
import SearchPalette from './SearchPalette.vue'
import { navSections as sections, navBottom, viewKey } from '../nav'
import { startNotices, onNotice } from '../notices'
import { useSession } from '../stores/session'
import { useFlash } from '../stores/flash'
import { get } from '../api/client'
import { realtime } from '../realtime'
import { n, timeUntil } from '../format'
import { showLoot } from '../loot'

const session = useSession()
const flash = useFlash()
const route = useRoute()
const navOpen = ref(false)
const raidLive = ref(false)
const bossLive = ref(false)
const tradesWaiting = ref(0)
const partyWaiting = ref(0)
const guildWaiting = ref(0)

// Away on an expedition: a reminder on every page of what waits until you're back.
const clock = ref(Date.now())
const clockTimer = window.setInterval(() => (clock.value = Date.now()), 30000)
onUnmounted(() => clearInterval(clockTimer))
const awayUntil = computed(() => {
  const until = session.character?.expedition_until
  return until && new Date(until).getTime() > clock.value ? until : null
})

const isActive = (to: string) => route.path === to || (to !== '/' && route.path.startsWith(to))

watch(() => route.fullPath, () => {
  navOpen.value = false
  if (['/party', '/guild', '/trades'].includes(route.path)) setTimeout(checkRaids, 1500)
})

async function checkRaids() {
  if (!session.signedIn) return
  try {
    const [r, t, p, g] = await Promise.all([get<{ events: unknown[]; world: { status: string } | null }>('/raids'), get<{ incoming: unknown[] }>('/trades'), get<{ invites: unknown[] }>('/party'), get<{ invites: unknown[] }>('/guild')])
    raidLive.value = r.events.length > 0
    bossLive.value = r.world?.status === 'active'
    tradesWaiting.value = t.incoming.length
    partyWaiting.value = p.invites.length
    guildWaiting.value = g.invites.length
  } catch { /* the badges are a nicety */ }
}
let timer: number | undefined
// Sticky bars inside pages sit below the top bar, whose height changes when it wraps on phones.
const topbar = ref<HTMLElement | null>(null)
const topbarSize = new ResizeObserver(([e]) =>
  document.documentElement.style.setProperty('--topbar-h', `${(e.target as HTMLElement).offsetHeight}px`))
// The menu can mount before the session has loaded: check the badges as soon as you're signed in.
watch(() => session.signedIn, (yes) => {
  if (!yes) return
  checkRaids()
  if (session.user) startNotices(session.user.id)
})
onMounted(() => {
  if (topbar.value) topbarSize.observe(topbar.value)
  checkRaids()
  timer = window.setInterval(checkRaids, 60000)
  realtime()?.channel('raids').listen('.raid.updated', checkRaids)
  // Fights and party news, wherever you are in the game.
  if (session.user) startNotices(session.user.id)
  onNotice((note) => {
    const d = note.data
    if (note.type === 'party.xp') {
      flash.show('success', `+${n(d.xp)} xp` + (d.silver ? `, +${n(d.silver)} silver` : '') + `: ${d.from} defeated a ${d.enemy}.`)
      session.refresh().catch(() => {})
    } else if (note.type === 'admin') {
      flash.show('info', d.text, 8000)
      session.refresh().catch(() => {})
    } else if (note.type === 'party.invite') {
      flash.show('info', `${d.from} invited you to their party. Open Party to accept.`, 8000)
      partyWaiting.value++
    } else if (note.type === 'guild.invite') {
      flash.show('info', `${d.from} invited you to the guild ${d.guild}. Open Guild to accept.`, 8000)
      guildWaiting.value++
    } else if (note.type === 'raid.won') {
      // A boss you fought fell to someone else's blow: your share, over whatever page you're on.
      flash.show('success', `${d.headline}${d.by ? ` by ${d.by}'s blow` : ''}! You placed #${d.rank}: +${n(d.silver)} silver, +${n(d.xp)} xp.`, 8000)
      showLoot(Object.entries(d.counts ?? {}).map(([id, q]) => ({ type: 'loot', message: '', data: { item_id: Number(id), quantity: q } })), d.items ?? [], d.boss)
      session.refresh().catch(() => {})
    } else if (note.type === 'encounter' && route.path !== '/hunt') {
      const e = d.encounter
      if (d.event === 'joined') flash.show('info', `${d.by} joined your fight against the ${e.enemy.name}.`)
      else if (d.event === 'won') {
        flash.show('success', `The ${e.enemy.name} fell to ${d.by}!` + (d.rewards ? ` +${n(d.rewards.silver)} silver, +${n(d.rewards.xp)} xp.` : ''))
        session.refresh().catch(() => {})
      }
    }
  })
  // Regeneration happens server-side every minute; refresh the bars to match.
  window.setInterval(() => session.signedIn && !document.hidden && session.refresh().catch(() => {}), 60000)
})
onUnmounted(() => {
  clearInterval(timer)
  topbarSize.disconnect()
})

async function logout() {
  await session.logout()
}
</script>

<template>
  <div :class="['app', { 'with-nav': session.signedIn, 'nav-open': navOpen }]">
    <header ref="topbar" class="topbar">
      <RouterLink class="brand" to="/">trade<span>Game</span></RouterLink>
      <div v-if="session.character" class="me">
        <RouterLink class="me-name" to="/character"><Sigil :name="session.character.name" /> <span>{{ session.character.name }}</span> <span class="lvl">Lv {{ session.character.level }}</span></RouterLink>
        <div class="me-bars">
          <StatBar :cur="session.character.hp" :max="session.character.max_hp" kind="hp" label="Health" :track="session.character.id" />
          <StatBar :cur="session.character.energy" :max="session.character.max_energy" kind="energy" label="Energy" :track="session.character.id" />
          <StatBar :cur="session.character.exp" :max="Math.max(1, session.character.exp_to_next)" :level="session.character.level" :track="session.character.id" kind="xp" label="Experience" />
        </div>
        <div class="wallet">
          <WalletAmount :value="session.character.silver" icon="silver" title="Silver" />
          <WalletAmount :value="session.character.gold" icon="gold" title="Gold" />
          <WalletAmount :value="session.character.dust" icon="dust" title="Dust" />
        </div>
      </div>
      <SearchPalette v-if="session.signedIn" />
      <NotificationBell v-if="session.signedIn" />
      <button v-if="session.signedIn" class="nav-toggle" type="button" aria-label="Menu" @click="navOpen = !navOpen"><Icon name="menu" /></button>
      <nav v-else class="guest-links"><RouterLink to="/login" class="btn btn-ghost">Log in</RouterLink> <RouterLink to="/register" class="btn">Create account</RouterLink></nav>
    </header>

    <nav v-if="session.signedIn" id="sidenav" class="sidenav">
      <div v-for="sec in sections" :key="sec.title" class="nav-section">
        <div class="nav-heading">{{ sec.title }}</div>
        <RouterLink v-for="[to, label, ico] in sec.links" :key="to" :to="to" :class="{ active: isActive(to) }">
          <Icon :name="ico" /><span>{{ label }}</span><span v-if="to === '/hunt' && bossLive" class="boss-live" title="The world boss is roaming" aria-label="World boss active"><Icon name="boss" /></span><span v-if="to === '/raids' && raidLive" class="boss-live" title="A raid is live" aria-label="Raid live"><Icon name="boss" /></span><span v-if="to === '/trades' && tradesWaiting" class="tab-count">{{ tradesWaiting }}</span><span v-if="to === '/party' && partyWaiting" class="tab-count">{{ partyWaiting }}</span><span v-if="to === '/guild' && guildWaiting" class="tab-count">{{ guildWaiting }}</span>
        </RouterLink>
      </div>
      <div class="nav-bottom">
        <RouterLink v-for="[to, label, ico] in navBottom" :key="to" :to="to" :class="{ active: isActive(to) }"><Icon :name="ico" /><span>{{ label }}</span></RouterLink>
        <RouterLink v-if="session.user?.is_admin" to="/admin" :class="{ active: isActive('/admin') }"><span class="nav-glyph">★</span><span>Admin</span></RouterLink>
        <RouterLink to="/settings" :class="{ active: isActive('/settings') }"><span class="nav-glyph">⚙</span><span>Settings</span></RouterLink>
        <a class="logout" href="#" @click.prevent="logout">Log out</a>
      </div>
    </nav>
    <div v-if="navOpen" class="nav-scrim" @click="navOpen = false"></div>

    <main class="content">
      <div v-if="awayUntil" class="expedition-banner" role="status">
        <Icon name="compass" />
        <span>You're away on an expedition for another <b>{{ timeUntil(awayUntil, clock) }}</b>. Hunting, raids, attacks and training wait until you're back, and nobody can attack you. Markets, crates, the workshop and alchemy are open.</span>
        <RouterLink v-if="route.path !== '/expedition'" class="btn btn-ghost btn-sm" to="/expedition">Expedition</RouterLink>
      </div>
      <RouterView v-slot="{ Component }"><component :is="Component" :key="viewKey" /></RouterView>
    </main>
    <!-- Notices float over the page so nothing underneath moves. -->
    <TransitionGroup tag="div" name="toast" class="toasts" aria-live="polite">
      <div v-for="f in flash.items" :key="f.id" :class="['flash', 'toast', 'flash-' + f.kind]" role="status" title="Click to dismiss" @click="flash.dismiss(f.id)">{{ f.text }}</div>
    </TransitionGroup>

    <nav v-if="session.signedIn" class="tabbar">
      <RouterLink to="/hunt"><Icon name="sword" /><span>Hunt</span><span v-if="bossLive" class="boss-live" aria-label="World boss active"><Icon name="boss" /></span></RouterLink>
      <RouterLink to="/character#bags"><Icon name="bag" /><span>Items</span></RouterLink>
      <RouterLink to="/raids"><Icon name="boss" /><span>Raids</span><span v-if="raidLive" class="boss-live" aria-label="Raid live"><Icon name="boss" /></span></RouterLink>
      <RouterLink to="/ranks"><Icon name="skull" /><span>PvP</span></RouterLink>
      <button type="button" @click="navOpen = !navOpen"><Icon name="menu" /><span>More</span></button>
    </nav>
    <footer class="foot">tradeGame v2</footer>
    <ChatDock v-if="session.signedIn" />
    <PlayerMenu v-if="session.signedIn" />
    <AttackAlert v-if="session.signedIn" />
    <DeathOverlay v-if="session.signedIn" />
    <LootOverlay v-if="session.signedIn" />
    <ConfirmDialog />
  </div>
</template>
