import { defineStore } from 'pinia'

export interface Flash { id: number; kind: 'success' | 'danger' | 'info' | 'warning'; text: string }
let seq = 0

/** Short-lived messages, shown as toasts floating over the page (see AppShell). */
export const useFlash = defineStore('flash', {
  state: () => ({ items: [] as Flash[] }),
  actions: {
    show(kind: Flash['kind'], text: string, ms = 5000) {
      const f = { id: ++seq, kind, text }
      this.items.push(f)
      setTimeout(() => this.dismiss(f.id), ms)
    },
    dismiss(id: number) {
      this.items = this.items.filter((f) => f.id !== id)
    },
    /** Show an API error's message (validation errors included). */
    error(e: unknown) {
      const err = e as { message?: string; errors?: Record<string, string[]> }
      const first = err.errors ? Object.values(err.errors)[0]?.[0] : undefined
      this.show('danger', first ?? err.message ?? 'Something went wrong.')
    },
  },
})
