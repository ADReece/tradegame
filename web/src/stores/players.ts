import { defineStore } from 'pinia'
import { ref } from 'vue'
import type { ActionResult } from '../api/types'

/** A settled fight, as you saw it (attacker, or defender who countered). */
export interface FightResult extends ActionResult { outcome: 'win' | 'loss' | 'draw'; silver: number; rating_change: number; countered: boolean; defender: { name: string } }
/** An attack waiting out its counter window. */
export interface PendingAttack { id: number; attacker: string; attacker_level: number; defender: string; resolves_at: string; seconds: number; counter_atk_pct: number }

/**
 * What happens when you click a player's name anywhere: a small menu
 * (Profile, Whisper, Trade, Attack), the profile popup and the attack
 * preview. PlayerMenu in the app shell renders them, so every page shares one.
 */
export const usePlayers = defineStore('players', () => {
  const menu = ref<{ name: string; x: number; y: number; isBot: boolean } | null>(null)
  const profile = ref<string | null>(null)
  const previewing = ref<string | null>(null)
  /** Set to a name to start a whisper to them in the chat dock. */
  const whisperTo = ref<string | null>(null)
  /** Goes up after every attack, so pages showing ratings can reload. */
  const attacks = ref(0)
  /** The fight result shown in a popup. */
  const result = ref<FightResult | null>(null)

  function showResult(r: FightResult) {
    result.value = r
    attacks.value++
  }

  function openMenu(name: string, e: MouseEvent, isBot = false) {
    const r = (e.currentTarget as HTMLElement | null)?.getBoundingClientRect()
    menu.value = { name, x: r ? r.left : e.clientX, y: r ? r.bottom + 4 : e.clientY, isBot }
  }
  const close = () => {
    menu.value = null
    profile.value = null
  }
  function showProfile(name: string) {
    menu.value = null
    profile.value = name
  }
  function whisper(name: string) {
    close()
    whisperTo.value = name
  }
  function previewAttack(name: string) {
    close()
    previewing.value = name
  }

  return { menu, profile, previewing, whisperTo, attacks, result, showResult, openMenu, closeMenu: () => (menu.value = null), showProfile, whisper, previewAttack }
})
