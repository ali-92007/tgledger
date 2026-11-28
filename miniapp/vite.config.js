import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'

// Production build lands in ../public/app so the same web root serves the bot webhook, the API and the mini app:
//   public/index.php   webhook      public/api.php  JSON API      public/app/  this project
export default defineConfig({
  plugins: [vue()],
  base: './',
  build: {
    outDir: '../public/app',
    emptyOutDir: true,
    target: 'es2019',
  },
  server: {
    host: true,
    port: 5173,
    // `php -S localhost:8080 -t public` in the project root, then `npm run dev`
    proxy: {
      '/api.php': { target: process.env.VITE_PHP_ORIGIN || 'http://localhost:8080', changeOrigin: true },
    },
  },
})
