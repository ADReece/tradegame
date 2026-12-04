// An in-game confirmation dialog, used instead of the browser's confirm().
import { ref } from 'vue'

export interface ConfirmAsk { title: string; body: string; warning?: string; action: string; danger?: boolean }
export const confirmAsk = ref<ConfirmAsk | null>(null)
let settle: ((yes: boolean) => void) | undefined

/** Resolves true when the player confirms, false when they cancel. */
export function askConfirm(ask: ConfirmAsk): Promise<boolean> {
  settle?.(false)
  confirmAsk.value = ask
  return new Promise((resolve) => { settle = resolve })
}
export function answerConfirm(yes: boolean) {
  confirmAsk.value = null
  settle?.(yes)
  settle = undefined
}
