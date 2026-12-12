import assert from 'node:assert/strict';
import test from 'node:test';
import { contrastLevel, contrastRatio, isReadable, parseHex } from '../src/design/contrast';
import { readFileSync } from 'node:fs';
import { motionMs, readDesignTokens, SPACE_SCALE } from '../src/design/tokens';

/**
 * The token layer, checked without a browser.
 *
 * In Node there is no document, so the reader falls back to the values that ship
 * in `design-system.css`. That is the behaviour being pinned: the fallback has to
 * be the real palette, and the workspace ramp has to be readable — every pair of
 * text and surface the interface actually uses has to clear WCAG AA.
 */

const light = readDesignTokens('light');
const dark = readDesignTokens('dark');

test('the light fallback is the documented palette', () => {
  assert.equal(light.color.brand.purple, '#6A0DAD');
  assert.equal(light.color.brand.slate, '#708090');
  assert.equal(light.color.brand.gold, '#B8860B');
  assert.equal(light.color.role.background, '#F5F5F5');
  assert.equal(light.color.role.surface1, '#FFFFFF');
});

test('the dark fallback uses the shared dark surface set', () => {
  assert.equal(dark.color.role.background, '#0B0A10');
  assert.equal(dark.color.role.surface1, '#12101A');
  assert.equal(dark.color.role.text, '#F5F2FA');
});

test('the spacing scale is one 4pt ramp', () => {
  assert.equal(SPACE_SCALE.s1, 4);
  assert.equal(SPACE_SCALE.s4, 16);
  assert.equal(SPACE_SCALE.s10, 40);
  for (const value of Object.values(SPACE_SCALE)) assert.equal(value % 4, 0);
});

test('the type ramp is ordered and never below the legibility floor', () => {
  const sizes = [
    light.type.display,
    light.type.h1,
    light.type.h2,
    light.type.h3,
    light.type.h4,
    light.type.h5,
    light.type.h6,
    light.type.bodyLarge,
    light.type.body,
    light.type.bodySmall,
    light.type.caption,
  ].map((step) => Number.parseFloat(step.size));

  for (let index = 1; index < sizes.length; index += 1) {
    assert.ok((sizes[index] ?? 0) <= (sizes[index - 1] ?? 0), `step ${index} is larger than the one above it`);
  }
  assert.ok((sizes[sizes.length - 1] ?? 0) >= 0.8125);
  assert.ok((sizes[sizes.length - 2] ?? 0) >= 0.9375);
});

test('radius is a ramp, not one value repeated', () => {
  const { xs, sm, md, lg, xl } = light.radius;
  assert.ok(xs < sm && sm < md && md < lg && lg < xl);
  assert.equal(light.radius.md, 10);
});

test('motion durations are short', () => {
  assert.equal(motionMs(light.motion.instant), 80);
  assert.equal(motionMs(light.motion.fast), 120);
  assert.equal(motionMs(light.motion.normal), 180);
  assert.ok(motionMs(light.motion.medium) <= 240);
});

test('every text/surface pair the interface uses meets AA in light', () => {
  const surface = light.color.role.surface1;
  assert.ok(isReadable(light.color.role.text, light.color.role.background), 'text on background');
  assert.ok(isReadable(light.color.role.text, surface), 'text on surface');
  assert.ok(isReadable(light.color.role.textSecondary, surface), 'secondary text on surface');
  assert.ok(isReadable(light.color.role.textMuted, surface), 'muted text on surface');
  assert.ok(isReadable('#FFFFFF', light.color.brand.purple), 'button label on primary');
});

test('every text/surface pair the interface uses meets AA in dark', () => {
  const surface = dark.color.role.surface1;
  assert.ok(isReadable(dark.color.role.text, dark.color.role.background), 'text on background');
  assert.ok(isReadable(dark.color.role.text, surface), 'text on surface');
  assert.ok(isReadable(dark.color.role.textSecondary, surface), 'secondary text on surface');
  assert.ok(isReadable(dark.color.role.textMuted, surface), 'muted text on surface');
});

test('hex parsing accepts the forms the token file uses and refuses the rest', () => {
  assert.deepEqual(parseHex('#fff'), [255, 255, 255]);
  assert.deepEqual(parseHex('#6A0DAD'), [106, 13, 173]);
  assert.equal(parseHex('rgb(0,0,0)'), null);
  assert.equal(parseHex('var(--nv-text)'), null);
});

test('every token the theme reads exists in the shared stylesheet', () => {
  // The theme reads custom properties rather than holding its own palette, so a
  // rename in design-system.css must not leave the app silently on a fallback.
  const css = readFileSync(new URL('../../../public/assets/design-system.css', import.meta.url), 'utf8');
  const declared = new Set(Array.from(css.matchAll(/(--nv-[a-z0-9-]+)\s*:/g), (match) => match[1]));
  const used = [
    '--nv-purple', '--nv-purple-strong', '--nv-purple-hover', '--nv-purple-soft', '--nv-purple-line',
    '--nv-slate', '--nv-slate-soft', '--nv-slate-line',
    '--nv-gold', '--nv-gold-strong', '--nv-gold-soft', '--nv-gold-line',
    '--nv-success', '--nv-success-soft', '--nv-success-line',
    '--nv-warning', '--nv-warning-soft', '--nv-warning-line',
    '--nv-danger', '--nv-danger-soft', '--nv-danger-line',
    '--nv-info', '--nv-info-soft', '--nv-info-line',
    '--nv-bg', '--nv-surface-1', '--nv-surface-2', '--nv-surface-3',
    '--nv-border', '--nv-border-strong', '--nv-text', '--nv-text-2', '--nv-text-muted',
    '--nv-font-fa', '--nv-font-en', '--nv-font-code',
    '--nv-r-xs', '--nv-r-sm', '--nv-r-md', '--nv-r-lg', '--nv-r-xl',
    '--nv-shadow-sm', '--nv-shadow-md', '--nv-shadow-lg',
    '--nv-t-instant', '--nv-t-fast', '--nv-t-normal', '--nv-t-medium',
    '--nv-ease', '--nv-ease-in', '--nv-ease-out',
    '--nv-s1', '--nv-s4',
  ];
  const missing = used.filter((name) => !declared.has(name));
  assert.deepEqual(missing, [], `missing from design-system.css: ${missing.join(', ')}`);
});

test('the dark theme in the stylesheet overrides the surfaces, not just the accents', () => {
  const css = readFileSync(new URL('../../../public/assets/design-system.css', import.meta.url), 'utf8');
  const start = css.indexOf('[data-theme="dark"]');
  assert.ok(start > -1, 'the stylesheet declares a dark theme');
  const block = css.slice(start, css.indexOf('}', start));
  for (const name of ['--nv-bg', '--nv-surface-1', '--nv-border', '--nv-text']) {
    assert.ok(block.includes(`${name}:`), `the dark block does not set ${name}`);
  }
});

test('contrast math matches the reference values', () => {
  const blackWhite = contrastRatio('#000000', '#FFFFFF');
  assert.ok(blackWhite !== null && Math.abs(blackWhite - 21) < 0.01);
  assert.equal(contrastRatio('#FFFFFF', '#FFFFFF'), 1);
  assert.equal(contrastLevel(null), 'fail');
});
