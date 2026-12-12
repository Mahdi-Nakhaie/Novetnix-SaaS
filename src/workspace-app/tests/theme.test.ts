import assert from 'node:assert/strict';
import test from 'node:test';
import { createWorkspaceTheme } from '../src/design/theme';
import { SPACE_SCALE } from '../src/design/tokens';

/**
 * The theme's contract.
 *
 * These cases run without a browser, so the token reader falls back to the
 * documented values — which is itself worth pinning: the fallback must agree
 * with `design-system.css`, or a page that fails to load the stylesheet would
 * quietly paint a different brand.
 */

const light = createWorkspaceTheme('light');
const dark = createWorkspaceTheme('dark');

test('direction is right-to-left in both modes', () => {
  assert.equal(light.direction, 'rtl');
  assert.equal(dark.direction, 'rtl');
});

test('the palette carries the brand and every semantic role', () => {
  assert.equal(light.palette.primary.main, '#6A0DAD');
  assert.equal(light.palette.secondary.main, '#708090');
  assert.ok(light.palette.success.main);
  assert.ok(light.palette.warning.main);
  assert.ok(light.palette.error.main);
  assert.ok(light.palette.info.main);
  assert.equal(light.palette.background.default, '#F5F5F5');
  assert.equal(light.palette.background.paper, '#FFFFFF');
  assert.equal(light.palette.text.primary, '#211B2A');
  assert.equal(light.palette.text.secondary, '#62596D');
  assert.ok(light.palette.divider);
  // The extra roles the workspace components read.
  assert.ok(light.palette.surface[2]);
  assert.ok(light.palette.border.strong);
});

test('the dark mode darkens the surfaces and lifts the primary reading colour', () => {
  assert.equal(dark.palette.mode, 'dark');
  assert.equal(dark.palette.background.default, '#0B0A10');
  assert.equal(dark.palette.background.paper, '#12101A');
  assert.equal(dark.palette.text.primary, '#F5F2FA');
  // Brand purple on a near-black page is unreadable, so the dark primary is the
  // lighter shade the shared dark theme already defines.
  assert.equal(dark.palette.primary.main, '#A65AE0');
  assert.notEqual(dark.palette.primary.main, light.palette.primary.main);
});

test('spacing is the 4pt grid, so p:4 is 16px', () => {
  assert.equal(light.spacing(1), `${SPACE_SCALE.s1}px`);
  assert.equal(light.spacing(4), `${SPACE_SCALE.s4}px`);
  assert.equal(light.spacing(4), '16px');
});

test('the type ramp keeps the reading size at or above 16px', () => {
  assert.equal(light.typography.body1.fontSize, '1rem');
  assert.equal(light.typography.body2.fontSize, '0.9375rem');
  assert.equal(light.typography.h1.fontSize, '2rem');
  assert.equal(light.typography.h4.fontSize, '1.25rem');
  // Persian needs the taller line box; the theme states it rather than leaving
  // it to the browser default.
  assert.equal(light.typography.body1.lineHeight, 1.85);
});

test('the display and code variants exist and are distinct', () => {
  assert.equal(light.typography.display.fontSize, '2.5rem');
  assert.equal(light.typography.code.fontFamily?.includes('JetBrains Mono'), true);
  assert.equal(light.typography.code.direction, 'ltr');
});

test('breakpoints are the widths the workspace already switches at', () => {
  assert.deepEqual(light.breakpoints.values, { xs: 0, sm: 480, md: 760, lg: 900, xl: 1180 });
});

test('shadows are a plateau of three depths, not twenty-five', () => {
  const distinct = new Set(light.shadows);
  assert.equal(light.shadows[0], 'none');
  // none + sm + md + lg
  assert.equal(distinct.size, 4);
  assert.equal(light.shadows[3], light.shadows[1]);
  assert.equal(light.shadows[9], light.shadows[5]);
});

test('the shape is the token radius', () => {
  assert.equal(light.shape.borderRadius, 10);
});

test('transitions use the token durations', () => {
  assert.equal(light.transitions.duration.shortest, 80);
  assert.equal(light.transitions.duration.shorter, 120);
  assert.equal(light.transitions.duration.standard, 240);
});

/** MUI types an override as a union of object and function; only objects are read here. */
const styles = (value: unknown): Record<string, unknown> =>
  typeof value === 'object' && value !== null ? (value as Record<string, unknown>) : {};

test('component overrides replace MUI defaults that do not belong in an IDE', () => {
  const button = light.components?.MuiButton;
  assert.ok(button);
  // Uppercase button text is the most visible material default.
  assert.equal(styles(button.styleOverrides?.root)['textTransform'], 'none');
  assert.equal(styles(button.styleOverrides?.root)['minHeight'], 40);
  assert.equal(button.defaultProps?.disableElevation, true);

  const chip = light.components?.MuiChip;
  assert.equal(styles(chip?.styleOverrides?.root)['height'], 28);

  const input = light.components?.MuiOutlinedInput;
  assert.equal(styles(input?.styleOverrides?.root)['minHeight'], 44);

  assert.ok(light.components?.MuiDialog);
  assert.ok(light.components?.MuiTooltip);
  assert.ok(light.components?.MuiTabs);
  assert.ok(light.components?.MuiSkeleton);
  assert.ok(light.components?.MuiScopedCssBaseline);
});

test('the tooltip inverts with the mode instead of vanishing', () => {
  const lightTip = styles(light.components?.MuiTooltip?.styleOverrides?.tooltip)['backgroundColor'];
  const darkTip = styles(dark.components?.MuiTooltip?.styleOverrides?.tooltip)['backgroundColor'];
  assert.notEqual(lightTip, darkTip);
});

test('a theme is rebuilt for each mode and never shares state', () => {
  assert.notEqual(light, dark);
  assert.equal(light.palette.mode, 'light');
  assert.equal(dark.palette.mode, 'dark');
});
