import tailwindcss from '@tailwindcss/vite'
import react from '@vitejs/plugin-react'
import laravel from 'laravel-vite-plugin'
import { defineConfig } from 'vite'

export default defineConfig({
  plugins: [laravel({ input: ['resources/css/app.css', 'resources/js/app.tsx', 'resources/js/field.ts'], refresh: true }), react(), tailwindcss()],
  resolve: { alias: { '@': '/resources/js' } },
  // Function names stay readable in the error log. They add little to the size.
  build: { rolldownOptions: { output: { keepNames: true } } },
  server: { host: 'localhost', watch: { ignored: ['**/storage/**', '**/vendor/**'] } },
})
