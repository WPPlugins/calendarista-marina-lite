import { resolve } from 'node:path';
import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

/**
 * Virtual @wordpress/i18n module (Solo's proven shim): the bundle never
 * imports the npm package — every i18n call proxies to window.wp.i18n at
 * runtime (enqueued as a script dependency) and falls back to identity when
 * absent, so translation has no load-order dependency.
 */
const wpI18nVirtualPlugin = {
  name: 'wp-i18n-virtual',
  resolveId(id) {
    if (id === '@wordpress/i18n') return '\0wp-i18n-virtual';
  },
  load(id) {
    if (id === '\0wp-i18n-virtual') {
      return `
function getWpI18n() {
  try {
    if (typeof window === 'undefined') return undefined;
    return window.wp?.i18n;
  } catch {
    return undefined;
  }
}
export const __ = (text, domain) => {
  const i18n = getWpI18n();
  return i18n?.__ ? i18n.__(text, domain) : text;
};
export const _n = (single, plural, number, domain) => {
  const i18n = getWpI18n();
  return i18n?._n ? i18n._n(single, plural, number, domain) : (number === 1 ? single : plural);
};
export const _x = (text, context, domain) => {
  const i18n = getWpI18n();
  return i18n?._x ? i18n._x(text, context, domain) : text;
};
export const sprintf = (...args) => {
  const i18n = getWpI18n();
  return i18n?.sprintf ? i18n.sprintf(...args) : args[0];
};
`;
    }
  },
};

export default defineConfig({
  plugins: [react(), wpI18nVirtualPlugin],
  base: './',
  define: {
    'process.env.NODE_ENV': JSON.stringify('production'),
    'process.env': '{}',
  },
  build: {
    outDir: resolve(__dirname, 'admin/build'),
    emptyOutDir: true,
    sourcemap: false,
    rollupOptions: {
      input: {
        'calendarista-marina': resolve(__dirname, 'admin/src/index.tsx'),
      },
      output: {
        dir: resolve(__dirname, 'admin/build'),
        format: 'es',
        entryFileNames: '[name].js',
        assetFileNames: (assetInfo) =>
          assetInfo.name && assetInfo.name.endsWith('.css')
            ? 'calendarista-marina.css'
            : 'assets/[name][extname]',
      },
    },
  },
});
