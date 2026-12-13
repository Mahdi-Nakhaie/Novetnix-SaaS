import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

const projectRoot = fileURLToPath(new URL('.', import.meta.url));
// The build is consumed by PHP, not by an index.html: PHP reads manifest.json
// and prints the tags itself. The output therefore has to sit inside the public
// document root, at the one path the workspace asset loader knows about.
const outDir = fileURLToPath(new URL('../../public/assets/ws', import.meta.url));

export default defineConfig({
  root: projectRoot,
  // The public path every emitted file is served from. Without it Vite assumes
  // the document root, and the runtime preload helper — which fetches a lazily
  // loaded chunk's stylesheet — would ask for `/ws-…css` instead of
  // `/assets/ws/ws-…css`. The entry itself is linked by PHP from the manifest
  // and is unaffected; this is what makes the *second* chunk resolve.
  base: '/assets/ws/',
  plugins: [react()],
  // No environment file is read. Anything Vite inlined into the bundle would be
  // public by definition, and this app needs no build-time configuration: the
  // per-request bootstrap (project, CSRF token, plan) arrives from PHP instead.
  envDir: false,
  build: {
    outDir,
    // Every build must describe exactly what is deployed. A stale chunk left
    // behind by an earlier build would keep being served by nginx's immutable
    // cache rule, so the directory is cleared first.
    emptyOutDir: true,
    manifest: 'manifest.json',
    target: 'es2020',
    sourcemap: false,
    // Chunked CSS is left on: it is what puts a `css` list on the entry in the
    // manifest, and that list is how PHP knows which stylesheet belongs to this
    // bundle. A single entry still emits a single file.
    rollupOptions: {
      input: fileURLToPath(new URL('src/main.tsx', import.meta.url)),
      output: {
        // Content-hashed names are what makes nginx's `immutable` cache header
        // correct: a new build is a new URL, so no `?v=` has to be bumped by hand.
        entryFileNames: 'ws-[hash].js',
        chunkFileNames: 'chunk-[hash].js',
        assetFileNames: 'ws-[hash][extname]',
      },
    },
  },
});
