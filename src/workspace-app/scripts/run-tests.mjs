import { spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, rmSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';

/**
 * Runs the TypeScript test suites in plain Node.
 *
 * Node cannot execute a `.ts` entry that imports other `.ts` files without a
 * loader, so each suite is bundled first. esbuild is already the bundler Vite
 * uses, so this adds no second toolchain — it only makes the same source
 * runnable outside a browser.
 */

const root = fileURLToPath(new URL('..', import.meta.url));
const outputDir = fileURLToPath(new URL('../.tmp-tests', import.meta.url));
const suites = [
  'api-client.test',
  'bootstrap.test',
  'tokens.test',
  'theme.test',
  'components.test',
  'layout-state.test',
  'shell-css.test',
  'shell.test',
  'explorer-tree.test',
  'explorer-api.test',
  'explorer-css.test',
  'explorer-panel.test',
  'editor-tokenize.test',
  'workspace-documents.test',
  'notebook-cells.test',
  'notebook-markdown.test',
  'editor-pane.test',
  'notebook-pane.test',
  'terminal-pane.test',
  'run-panes.test',
  'datasets-pane.test',
  'guide-pane.test',
  'charts-pane.test',
  'workspace-settings.test',
];

rmSync(outputDir, { recursive: true, force: true });
mkdirSync(outputDir, { recursive: true });

let failed = 0;
for (const suite of suites) {
  const outfile = fileURLToPath(new URL(`../.tmp-tests/${suite}.mjs`, import.meta.url));
  await build({
    absWorkingDir: root,
    entryPoints: [`tests/${suite}.ts`, `tests/${suite}.tsx`].filter((candidate) => existsSync(fileURLToPath(new URL(`../${candidate}`, import.meta.url)))),
    outfile,
    bundle: true,
    format: 'esm',
    platform: 'node',
    target: 'node20',
    // The component suite renders JSX; esbuild compiles it with the automatic
    // runtime so a test file needs no React import just to return markup.
    jsx: 'automatic',
    // Resolve the way the browser build does. Several packages here (stylis-plugin-rtl
    // among them) ship an ESM file and a CommonJS file whose default export is an
    // object; resolving the CJS one under Node would hand the cache an object where
    // it expects a middleware function, and the test would fail on something the
    // deployed browser bundle does not do.
    mainFields: ['module', 'main'],
    conditions: ['import', 'module', 'browser', 'default'],
    // The suite imports Node's own modules; they must stay requires, not be
    // resolved into the bundle.
    external: ['node:*', 'jsdom'],
    logLevel: 'warning',
  });
  const result = spawnSync(process.execPath, [outfile], { stdio: 'inherit' });
  if (result.status !== 0) failed += 1;
}

if (failed > 0) {
  console.error(`\n${failed} test suite(s) failed.`);
  process.exit(1);
}
