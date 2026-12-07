/// <reference types="vitest/config" />
import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'

// In development the Laravel API runs on :8000; proxying keeps everything on one
// origin so Sanctum's cookie auth works exactly as in production.
const api = process.env.API_URL ?? 'http://127.0.0.1:8000'

export default defineConfig({
  plugins: [vue()],
  build: {
    rollupOptions: {
      output: {
        // Libraries change far less often than app code: keep them in their own
        // chunks so a deploy doesn't invalidate them in browser caches.
        manualChunks(id) {
          if (!id.includes('node_modules')) return
          if (/node_modules\/(laravel-echo|pusher-js)\//.test(id)) return 'realtime'
          return 'vendor'
        },
      },
    },
  },
  server: {
    port: 5173,
    proxy: {
      '/api': { target: api, changeOrigin: false },
      '/sanctum': { target: api, changeOrigin: false },
      '/auth': { target: api, changeOrigin: false },
      '/docs': { target: api, changeOrigin: false },
    },
  },
  test: { environment: 'jsdom' },
})
