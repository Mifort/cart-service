import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';

export default defineConfig({
  plugins: [vue()],
  base: '/cart/',
  build: {
    outDir: '../web/cart',
    emptyOutDir: true,
  },
});
