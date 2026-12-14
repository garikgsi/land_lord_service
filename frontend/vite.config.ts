import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';

export default defineConfig(({ mode }) => ({
  plugins: [vue()],
  base: mode === 'capacitor' ? './' : '/',
  build: {
    manifest: true,
    outDir: mode === 'capacitor' ? 'dist-mobile' : 'dist',
  },
  server: {
    proxy: {
      '/api': 'http://nginx',
      '/server': 'http://nginx',
      '/android/latest.json': 'http://nginx',
    },
  },
}));
