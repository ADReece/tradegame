import { createRouter, createWebHistory } from 'vue-router'
import { useSession } from './stores/session'

const page = (name: string) => () => import(`./views/${name}.vue`)

export const router = createRouter({
  history: createWebHistory(),
  scrollBehavior: (to, from) => (to.hash ? (to.path === from.path ? false : { el: to.hash, top: 70 }) : { top: 0 }),
  routes: [
    { path: '/', component: () => import('./views/HomeView.vue'), meta: { auth: true } },
    { path: '/welcome', component: page('LandingView'), meta: { guest: true } },
    { path: '/login', component: page('LoginView'), meta: { guest: true } },
    { path: '/register', component: page('RegisterView'), meta: { guest: true } },
    { path: '/hunt', component: page('HuntView'), meta: { auth: true } },
    { path: '/party', component: page('PartyView'), meta: { auth: true } },
    { path: '/guild', component: page('GuildView'), meta: { auth: true } },
    { path: '/character', component: page('CharacterView'), meta: { auth: true } },
    // Inventory now lives on the Character page; old links open the bags there.
    { path: '/inventory', redirect: (to) => ({ path: '/character', query: to.query, hash: '#bags' }) },
    { path: '/training', component: page('TrainingView'), meta: { auth: true } },
    { path: '/pets', component: page('PetsView'), meta: { auth: true } },
    { path: '/expedition', component: page('ExpeditionView'), meta: { auth: true } },
    { path: '/alchemy', component: page('AlchemyView'), meta: { auth: true } },
    { path: '/workshop', component: page('WorkshopView'), meta: { auth: true } },
    { path: '/crates', redirect: { path: '/character', query: { tab: 'crates' }, hash: '#bags' } },
    { path: '/shop', component: page('ShopView'), meta: { auth: true } },
    { path: '/merchant', component: page('MerchantView'), meta: { auth: true } },
    { path: '/trades', component: page('TradesView'), meta: { auth: true } },
    { path: '/exchange', redirect: { path: '/shop', query: { tab: 'exchange' } } },
    { path: '/auctions/:tab(sell|mine)?', component: page('AuctionsView'), meta: { auth: true } },
    { path: '/ranks', component: page('RanksView'), meta: { auth: true } },
    { path: '/raids', component: page('RaidsView'), meta: { auth: true } },
    { path: '/bestiary', component: page('BestiaryView'), meta: { auth: true } },
    { path: '/admin', component: page('AdminView'), meta: { auth: true, admin: true } },
    { path: '/admin/bosses', component: page('AdminBossesView'), meta: { auth: true, admin: true } },
    { path: '/admin/crates', component: page('AdminCratesView'), meta: { auth: true, admin: true } },
    { path: '/admin/economy', component: page('AdminEconomyView'), meta: { auth: true, admin: true } },
    { path: '/admin/levelling', component: page('AdminLevellingView'), meta: { auth: true, admin: true } },
    { path: '/admin/bots', component: page('AdminBotsView'), meta: { auth: true, admin: true } },
    { path: '/admin/balance', component: page('AdminBalanceView'), meta: { auth: true, admin: true } },
    { path: '/admin/simulator', component: page('AdminSimulatorView'), meta: { auth: true, admin: true } },
    { path: '/settings', component: page('SettingsView'), meta: { auth: true } },
    { path: '/:rest(.*)*', component: page('NotFoundView') },
  ],
})

router.beforeEach(async (to) => {
  const session = useSession()
  if (!session.loaded) await session.load()
  if (to.meta.auth && !session.signedIn) return to.path === '/' ? '/welcome' : { path: '/login', query: { next: to.fullPath } }
  if (to.meta.guest && session.signedIn) return '/'
  if (to.meta.admin && !session.user?.is_admin) return '/'
})
