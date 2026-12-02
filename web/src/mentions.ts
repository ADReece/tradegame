// Splits a game message around the items, creatures and players it names.
import type { ChatLink } from './api/types'

export type Part = { text: string; link?: ChatLink }

export function splitLinks(text: string, links: ChatLink[]): Part[] {
  let out: Part[] = [{ text }]
  // Longest first, so "Sword +11" wins over a plain "Sword" inside it.
  for (const link of [...links].sort((a, b) => b.text.length - a.text.length)) {
    let done = false
    out = out.flatMap((p) => {
      const i = done || p.link ? -1 : p.text.indexOf(link.text)
      if (i < 0) return [p]
      done = true
      return [{ text: p.text.slice(0, i) }, { text: link.text, link }, { text: p.text.slice(i + link.text.length) }]
    })
  }
  return out.filter((p) => p.text !== '')
}
