// Standalone vitest config. Does NOT touch the repo-root vite.config.ts / package.json.
// App files live outside this folder, so bare imports ('vue', 'pinia', ...) are resolved from
// tests/frontend/node_modules by the plugin below.
import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const here = path.dirname(fileURLToPath(import.meta.url))
const repo = path.resolve(here, '../..')

const resolveFromHere = {
  name: 'resolve-bare-from-tests-dir',
  enforce: 'pre',
  async resolveId(id, importer, opts) {
    if (!importer || importer.startsWith(here) || importer.includes('node_modules')) return null
    if (id.startsWith('.') || id.startsWith('/') || id.startsWith('@/') || id.startsWith('\0')) return null
    return this.resolve(id, path.join(here, 'noop.js'), { ...opts, skipSelf: true })
  },
}

export default defineConfig({
  plugins: [resolveFromHere, vue()],
  resolve: {
    alias: [
      { find: /^@\//, replacement: path.join(repo, 'resources') + '/' },
      { find: 'vue-i18n', replacement: 'vue-i18n/dist/vue-i18n.cjs.js' },
    ],
  },
  // repo-root postcss.config.js needs tailwind (not installed here): disable PostCSS, keep sass for <style lang="scss">
  css: { postcss: { plugins: [] } },
  server: { fs: { strict: false } },
  test: {
    root: here,
    environment: 'jsdom',
    globals: true,
    include: ['specs/**/*.spec.js'],
    setupFiles: ['./setup.js'],
    server: { deps: { inline: [/vue-i18n/] } },
  },
})
