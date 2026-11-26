import { resolve } from 'node:path';
import { defineConfig } from 'vite';

/**
 * The guest marina-map bundle: no React, no Mantine, no i18n dependency —
 * plain DOM/SVG that must survive inside any theme. Built separately so the
 * admin SPA's weight never reaches the front of house.
 */
export default defineConfig({
  plugins: [],
  base: './',
  define: {
    'process.env.NODE_ENV': JSON.stringify('production'),
    'process.env': '{}',
  },
  build: {
    outDir: resolve(__dirname, 'frontend/build'),
    emptyOutDir: true,
    sourcemap: false,
    rollupOptions: {
      input: {
        'calendarista-marina-map': resolve(__dirname, 'frontend/src/map.ts'),
      },
      output: {
        dir: resolve(__dirname, 'frontend/build'),
        format: 'es',
        entryFileNames: '[name].js',
        assetFileNames: (assetInfo) =>
          assetInfo.name && assetInfo.name.endsWith('.css')
            ? 'calendarista-marina-map.css'
            : 'assets/[name][extname]',
      },
    },
  },
});
