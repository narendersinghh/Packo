import tailwindcss from '@tailwindcss/vite'
import react from '@vitejs/plugin-react'
import laravel from 'laravel-vite-plugin'
import { defineConfig } from 'vite'

export default defineConfig({
  plugins: [laravel({ input: ['resources/css/app.css', 'resources/css/fonts.css', 'resources/js/app.tsx'], refresh: true }), react(), tailwindcss()],
  resolve: { alias: { '@': '/resources/js' } },
  server: { host: 'localhost', watch: { ignored: ['**/storage/**', '**/vendor/**'] } },
})
