import createCache, { type EmotionCache } from '@emotion/cache';
import { prefixer } from 'stylis';
import rtlPlugin from 'stylis-plugin-rtl';

/**
 * Emotion's cache for the workspace, bound to the request's CSP nonce.
 *
 * The page's policy is `style-src 'self' 'nonce-…'`: an injected `<style>` is
 * refused unless it carries the nonce of that response. Emotion writes the
 * `nonce` it is given onto every style element it creates, which is what makes
 * MUI usable under that policy without `unsafe-inline`.
 *
 * Plugin order matters. `prefixer` runs first and adds vendor prefixes; the RTL
 * transform runs second, on the already-prefixed declarations. Reversed, a
 * prefixed value such as `-webkit-transform-origin` would keep the physical side
 * it was written with and only the unprefixed twin would be flipped.
 */
export function createWorkspaceEmotionCache(nonce: string): EmotionCache {
  return createCache({
    // One key for the whole app, so every rule lands in one style element and
    // the cascade order stays predictable between the base and its overrides.
    key: 'nv-ws',
    nonce,
    // The workspace lives inside a page whose stylesheet is already loaded;
    // prepending keeps MUI's rules ahead of the later legacy overrides that are
    // still in the document, matching the order a normal stylesheet would have.
    prepend: true,
    stylisPlugins: [prefixer, rtlPlugin],
  });
}
