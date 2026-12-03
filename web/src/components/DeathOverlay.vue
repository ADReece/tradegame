<script setup lang="ts">
// When your health hits 0 (a lost hunt, PvP fight or raid strike, or someone
// beating you while you're away), the screen greys out and your soul rises
// off it. Click or press a key to skip.
import { onUnmounted, ref, watch } from 'vue'
import { useSession } from '../stores/session'

const session = useSession()
const showing = ref(0) // a new key restarts the animation
let timer: number | undefined

// Random but fixed per showing: where each spark starts and how it drifts.
const sparks = ref<{ x: number; delay: number; dur: number; size: number; drift: number }[]>([])

function play() {
  sparks.value = Array.from({ length: 18 }, () => ({
    x: 50 + (Math.random() - 0.5) * 18,
    delay: 0.5 + Math.random() * 1.6,
    dur: 1.8 + Math.random() * 1.4,
    size: 2 + Math.random() * 4,
    drift: (Math.random() - 0.5) * 60,
  }))
  showing.value++
  clearTimeout(timer)
  timer = window.setTimeout(close, 4600)
  window.addEventListener('keydown', close, { once: true })
}
function close() {
  showing.value = 0
  clearTimeout(timer)
  window.removeEventListener('keydown', close)
}

watch(
  () => [session.character?.id, session.character?.hp] as const,
  ([id, hp], old) => {
    const [oldId, oldHp] = old ?? []
    if (id !== undefined && id === oldId && hp === 0 && (oldHp ?? 0) > 0) play()
  },
)
onUnmounted(close)

defineExpose({ play })
</script>

<template>
  <Teleport to="body">
    <div v-if="showing" :key="showing" class="death" role="alert" aria-label="You have fallen" @click="close">
      <div class="death-veil"></div>
      <div class="death-soul" aria-hidden="true">
        <svg viewBox="0 0 120 200" width="156" height="260">
          <defs>
            <radialGradient id="soul-core" cx="50%" cy="30%" r="60%">
              <stop offset="0%" stop-color="#ffffff" stop-opacity="1" />
              <stop offset="45%" stop-color="#cfe9ff" stop-opacity="0.85" />
              <stop offset="100%" stop-color="#7fb8ff" stop-opacity="0" />
            </radialGradient>
            <linearGradient id="soul-tail" x1="0" y1="0" x2="0" y2="1">
              <stop offset="0%" stop-color="#e6f4ff" stop-opacity="0.9" />
              <stop offset="100%" stop-color="#7fb8ff" stop-opacity="0" />
            </linearGradient>
            <filter id="soul-glow" x="-50%" y="-50%" width="200%" height="200%">
              <feGaussianBlur stdDeviation="4" result="b" />
              <feMerge><feMergeNode in="b" /><feMergeNode in="SourceGraphic" /></feMerge>
            </filter>
          </defs>
          <g filter="url(#soul-glow)">
            <path class="death-tail" d="M60 40 C 82 70, 78 110, 66 150 C 60 170, 54 182, 58 198 C 46 180, 40 160, 44 132 C 40 100, 36 70, 60 40 Z" fill="url(#soul-tail)" />
            <circle cx="60" cy="48" r="30" fill="url(#soul-core)" />
            <circle cx="60" cy="46" r="11" fill="#ffffff" />
          </g>
        </svg>
      </div>
      <span v-for="(s, i) in sparks" :key="i" class="death-spark" aria-hidden="true"
        :style="{ left: s.x + '%', width: s.size + 'px', height: s.size + 'px', animationDelay: s.delay + 's', animationDuration: s.dur + 's', '--drift': s.drift + 'px' }"></span>
      <div class="death-text">
        <h2>You have fallen</h2>
        <p>Your soul drifts away… rest, heal, and fight again.</p>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.death { position: fixed; inset: 0; z-index: 200; overflow: hidden; cursor: pointer; animation: death-out 0.8s ease-in 3.8s forwards; }
.death-veil {
  position: absolute; inset: 0;
  background: radial-gradient(ellipse at 50% 75%, rgba(40, 60, 90, 0.35), rgba(5, 6, 10, 0.92) 70%);
  backdrop-filter: grayscale(1) brightness(0.55) blur(1px);
  -webkit-backdrop-filter: grayscale(1) brightness(0.55) blur(1px);
  animation: death-in 0.7s ease-out both;
}
.death-soul { position: absolute; left: 50%; top: 58%; margin-left: -78px; animation: soul-rise 3.6s cubic-bezier(.45, .05, .55, .95) 0.35s both; }
.death-soul svg { display: block; animation: soul-sway 1.2s ease-in-out infinite alternate; transform-origin: 50% 25%; }
.death-tail { animation: tail-flicker 0.5s ease-in-out infinite alternate; transform-origin: 50% 20%; }
.death-spark {
  position: absolute; top: 72%; border-radius: 50%; background: #dff1ff; box-shadow: 0 0 8px 2px rgba(150, 200, 255, 0.8);
  opacity: 0; animation-name: spark-rise; animation-timing-function: ease-out; animation-fill-mode: both;
}
.death-text { position: absolute; left: 0; right: 0; top: 30%; text-align: center; color: #e8eef7; padding: 0 16px; pointer-events: none; }
.death-text h2 {
  margin: 0; font-size: clamp(32px, 7vw, 64px); font-weight: 700; letter-spacing: 0.04em; color: #f3f6fb;
  text-shadow: 0 0 24px rgba(160, 200, 255, 0.55), 0 2px 0 rgba(0, 0, 0, 0.6);
  animation: title-in 1.4s ease-out 0.3s both;
}
.death-text p { margin: 10px 0 0; font-size: 15px; color: #a9b6c9; animation: fade-in 1s ease-out 1.1s both; }

@keyframes death-in { from { opacity: 0; } to { opacity: 1; } }
@keyframes death-out { to { opacity: 0; } }
@keyframes fade-in { from { opacity: 0; transform: translateY(6px); } to { opacity: 1; transform: none; } }
@keyframes title-in { from { opacity: 0; letter-spacing: 0.4em; filter: blur(6px); } to { opacity: 1; letter-spacing: 0.04em; filter: none; } }
@keyframes soul-rise {
  0% { transform: translateY(40px) scale(0.6); opacity: 0; }
  15% { opacity: 1; }
  70% { opacity: 0.95; }
  100% { transform: translateY(-85vh) scale(1.05); opacity: 0; }
}
@keyframes soul-sway { from { transform: translateX(-14px) rotate(-5deg); } to { transform: translateX(14px) rotate(5deg); } }
@keyframes tail-flicker { from { transform: scaleX(0.9) skewX(-4deg); } to { transform: scaleX(1.08) skewX(4deg); } }
@keyframes spark-rise {
  0% { opacity: 0; transform: translate(0, 0) scale(1); }
  20% { opacity: 1; }
  100% { opacity: 0; transform: translate(var(--drift), -55vh) scale(0.3); }
}

@media (prefers-reduced-motion: reduce) {
  .death-soul, .death-spark { display: none; }
  .death-text h2 { animation: fade-in 0.6s ease-out both; }
  .death-text p { animation: fade-in 0.6s ease-out 0.3s both; }
}
</style>
