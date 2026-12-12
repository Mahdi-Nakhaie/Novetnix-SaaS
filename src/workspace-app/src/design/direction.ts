import type { CSSProperties } from 'react';

/**
 * Direction for content whose direction is *not* the page's.
 *
 * The workspace is right-to-left, but a file path, a piece of code, an email or
 * a version string is left-to-right by nature. Flipping those to match the page
 * makes them read backwards, and wrapping them in `<bdi>` alone does not stop
 * the surrounding punctuation from jumping. These styles do both jobs: they set
 * the run's own direction and isolate it from its neighbours, so a path inside
 * a Persian sentence neither reverses nor drags the sentence's full stop.
 *
 * Families come from the shared token file rather than a copied stack, so the
 * monospace stays the one the editor uses.
 */
const MONO = 'var(--nv-font-code), ui-monospace, SFMono-Regular, Menlo, Consolas, monospace';
const LATIN = 'var(--nv-font-en), system-ui, sans-serif';

export const codeTextStyle: CSSProperties = {
  fontFamily: MONO,
  direction: 'ltr',
  unicodeBidi: 'isolate',
  textAlign: 'left',
};

/**
 * Identifiers and machine values — file names, URLs, e-mail addresses, commit
 * hashes. Latin face, left-to-right, isolated, and with tabular figures so a
 * column of numbers lines up.
 */
export const technicalTextStyle: CSSProperties = {
  fontFamily: LATIN,
  direction: 'ltr',
  unicodeBidi: 'isolate',
  textAlign: 'left',
  fontVariantNumeric: 'tabular-nums',
};

/** Persian digits and measured figures that belong to the page's own flow. */
export const numericTextStyle: CSSProperties = {
  fontVariantNumeric: 'tabular-nums',
};

/**
 * Props for a node that carries machine-readable text. Spreading this onto an
 * element sets both the HTML direction (for selection and the caret) and the
 * CSS isolation (for layout).
 */
export const ltrProps = {
  dir: 'ltr',
  lang: 'en',
} as const;
