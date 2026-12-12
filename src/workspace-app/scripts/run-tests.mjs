import { spawnSync } from 'node:child_process';
import { mkdirSync, rmSync } from 'node:fs';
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
const suites = ['api-client.test', 'bootstrap.test'];

rmSync(outputDir, { recursive: true, force: true });
mkdirSync(outputDir, { recursive: true });

let failed = 0;
for (const suite of suites) {
  const outfile = fileURLToPath(new URL(`../.tmp-tests/${suite}.mjs`, import.meta.url));
  await build({
    absWorkingDir: root,
    entryPoints: [`tests/${suite}.ts`],
    outfile,
    bundle: true,
    format: 'esm',
    platform: 'node',
    target: 'node20',
    // The suite imports Node's own modules; they must stay requires, not be
    // resolved into the bundle.
    external: ['node:*'],
    logLevel: 'warning',
  });
  const result = spawnSync(process.execPath, [outfile], { stdio: 'inherit' });
  if (result.status !== 0) failed += 1;
}

if (failed > 0) {
  console.error(`\n${failed} test suite(s) failed.`);
  process.exit(1);
}
