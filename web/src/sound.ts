// Game sound effects, synthesised with the Web Audio API (no audio files).
// Browsers only allow audio after a user gesture, so call unlock() from a click.

const KEY = 'sound.muted'
let ctx: AudioContext | null = null
let master: GainNode | null = null

function readMuted(): boolean {
  try {
    return localStorage.getItem(KEY) === '1'
  } catch {
    return false
  }
}

let muted = readMuted()

export function isMuted(): boolean {
  return muted
}

export function setMuted(v: boolean): void {
  muted = v
  try {
    localStorage.setItem(KEY, v ? '1' : '0')
  } catch { /* private mode */ }
  if (master) master.gain.value = v ? 0 : 0.25
}

/** Creates or resumes the audio context. Call from a click handler. */
export function unlock(): void {
  const AC = (window as unknown as { AudioContext?: typeof AudioContext; webkitAudioContext?: typeof AudioContext }).AudioContext
    ?? (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext
  if (!AC) return
  if (!ctx) {
    ctx = new AC()
    master = ctx.createGain()
    master.gain.value = muted ? 0 : 0.25
    master.connect(ctx.destination)
  }
  if (ctx.state === 'suspended') void ctx.resume()
}

function ready(): AudioContext | null {
  return ctx && master && !muted ? ctx : null
}

/** A single enveloped tone. */
function tone(freq: number, start: number, duration: number, type: OscillatorType = 'triangle', peak = 0.6, attack = 0.005) {
  const c = ready()
  if (!c) return
  const t = c.currentTime + start
  const osc = c.createOscillator()
  const g = c.createGain()
  osc.type = type
  osc.frequency.setValueAtTime(freq, t)
  g.gain.setValueAtTime(0.0001, t)
  g.gain.exponentialRampToValueAtTime(peak, t + attack)
  g.gain.exponentialRampToValueAtTime(0.0001, t + duration)
  osc.connect(g).connect(master!)
  osc.start(t)
  osc.stop(t + duration + 0.05)
}

/** The reel starting: a filtered noise sweep. */
export function whoosh(): void {
  const c = ready()
  if (!c) return
  const len = Math.floor(c.sampleRate * 0.7)
  const buf = c.createBuffer(1, len, c.sampleRate)
  const data = buf.getChannelData(0)
  for (let i = 0; i < len; i++) data[i] = (Math.random() * 2 - 1) * (1 - i / len)
  const src = c.createBufferSource()
  src.buffer = buf
  const bp = c.createBiquadFilter()
  bp.type = 'bandpass'
  bp.Q.value = 1.2
  const t = c.currentTime
  bp.frequency.setValueAtTime(300, t)
  bp.frequency.exponentialRampToValueAtTime(2500, t + 0.6)
  const g = c.createGain()
  g.gain.setValueAtTime(0.5, t)
  g.gain.exponentialRampToValueAtTime(0.0001, t + 0.7)
  src.connect(bp).connect(g).connect(master!)
  src.start(t)
}

/** A tile passing the marker. */
export function tick(): void {
  tone(1500 + Math.random() * 300, 0, 0.035, 'square', 0.18, 0.002)
}

/** The prize: grander the rarer it is (0 consumable … 6 mythic). */
export function reveal(rarity: number): void {
  const C5 = 523.25, E5 = 659.25, G5 = 783.99, C6 = 1046.5, E6 = 1318.5, G6 = 1568
  if (rarity <= 2) {
    tone(C5, 0, 0.25)
    tone(E5, 0.09, 0.35)
  } else if (rarity === 3) {
    ;[C5, E5, G5].forEach((f, i) => tone(f, i * 0.08, 0.4))
  } else if (rarity === 4) {
    ;[C5, E5, G5, C6].forEach((f, i) => tone(f, i * 0.07, 0.5))
    tone(E6, 0.32, 0.7, 'sine', 0.3)
  } else {
    // Legendary and Mythic: a held chord under a rising arpeggio.
    ;[261.63, 329.63, 392, 523.25].forEach((f) => tone(f, 0, rarity === 6 ? 2.2 : 1.6, 'sawtooth', 0.12, 0.05))
    ;[C5, E5, G5, C6, E6, G6].forEach((f, i) => tone(f, 0.05 + i * 0.07, 0.6, 'triangle', 0.45))
    if (rarity === 6) [C6, E6, G6, 2093].forEach((f, i) => tone(f, 0.6 + i * 0.09, 0.9, 'sine', 0.35))
  }
}
