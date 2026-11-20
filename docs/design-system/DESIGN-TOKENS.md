# Design Tokens

This document defines the canonical token layer. Tokens are starting standards; validate contrast and fit in context. If the repository already has a token implementation, map these values into it rather than creating a second system.

## Color tokens

```css
:root {
  /* Brand */
  --nv-brand-700: #6A0DAD;
  --nv-brand-800: #570B8D;
  --nv-brand-600: #7D20BD;
  --nv-brand-100: #F1E7F8;
  --nv-brand-50:  #F8F2FB;

  --nv-slate-700: #52616D;
  --nv-slate-600: #708090;
  --nv-slate-100: #E9EDF0;

  --nv-gold-700: #8F6800;
  --nv-gold-600: #B8860B;
  --nv-gold-100: #F8F0D9;

  /* Neutral */
  --nv-neutral-950: #17151A;
  --nv-neutral-900: #211E24;
  --nv-neutral-800: #37323B;
  --nv-neutral-700: #514B56;
  --nv-neutral-600: #6D6672;
  --nv-neutral-500: #89828E;
  --nv-neutral-400: #B0AAB4;
  --nv-neutral-300: #D4CFD8;
  --nv-neutral-200: #E7E3E9;
  --nv-neutral-100: #F1EEF3;
  --nv-neutral-50:  #F8F6F9;
  --nv-white: #FFFFFF;
  --nv-canvas: #F5F5F5;

  /* Semantic */
  --nv-success-700: #187348;
  --nv-success-100: #E5F4EC;
  --nv-warning-700: #8A5A00;
  --nv-warning-100: #FFF3D6;
  --nv-danger-700: #B42335;
  --nv-danger-100: #FCE8EA;
  --nv-info-700: #245C9A;
  --nv-info-100: #E8F1FB;

  /* Surfaces */
  --nv-bg: var(--nv-canvas);
  --nv-surface: var(--nv-white);
  --nv-surface-muted: var(--nv-neutral-50);
  --nv-surface-raised: var(--nv-white);
  --nv-border: var(--nv-neutral-200);
  --nv-border-strong: var(--nv-neutral-300);
  --nv-text: var(--nv-neutral-950);
  --nv-text-secondary: var(--nv-neutral-600);
  --nv-text-muted: var(--nv-neutral-500);
  --nv-focus: #7D20BD;
}
```

## Color usage rules

- Purple is for primary actions, selected navigation, key progress, and limited emphasis—not every heading and icon.
- Gold is an accent, not a second primary color. Use for premium markers or meaningful milestones.
- Slate supports secondary information and neutral navigation.
- Semantic colors communicate actual state only. Never use red/green decoratively.
- Text must meet WCAG AA contrast where applicable (4.5:1 normal text, 3:1 large text and essential UI boundaries).
- Do not rely on color alone to communicate status; pair it with text/icon/shape.

## Typography

Fonts:
- Persian: Vazirmatn.
- Latin UI: Inter.
- Code: JetBrains Mono.
- Use repository-hosted font assets where available; do not depend on an unverified external font CDN.

Type scale (desktop baseline; adjust responsively):

| Token | Size / line-height | Weight | Intended use |
|---|---:|---:|---|
| Display | 40 / 1.2 | 700 | Rare hero or major result headline |
| H1 | 32 / 1.3 | 700 | Page title |
| H2 | 24 / 1.35 | 700 | Major section title |
| H3 | 20 / 1.4 | 650–700 | Card group / panel title |
| H4 | 18 / 1.45 | 600 | Card title |
| Body-lg | 16 / 1.75 | 400–500 | Intro and prominent body |
| Body | 14 / 1.7 | 400 | Default UI copy |
| Body-sm | 13 / 1.6 | 400–500 | Supporting text |
| Label | 12 / 1.5 | 500–600 | Form labels, metadata |
| Caption | 11 / 1.45 | 400–500 | Dense metadata only |
| Button | 14 / 1.2 | 600 | Button labels |
| Code | 13 / 1.6 | 400 | Code and terminal |

Weight guidance:
- 400: long-form body and descriptions.
- 500: labels, metadata, subtle emphasis.
- 600: buttons, card titles, navigation emphasis.
- 700: page and section headings.
- 800: rare display emphasis only.
Avoid using 700/800 for every element. Do not use tiny text for essential information.

## Radius

| Token | Value | Use |
|---|---:|---|
| radius-xs | 4px | Tiny tags, compact controls |
| radius-sm | 8px | Inputs, small buttons |
| radius-md | 12px | Standard cards, menus |
| radius-lg | 16px | Large cards, panels |
| radius-xl | 20px | Feature panels, modal shells |
| radius-2xl | 24px | Hero/marketing surfaces, selective |
| radius-pill | 999px | Pills and avatars only |

Do not mix arbitrary radii in the same component family.

## Borders and elevation

- Standard border: 1px solid `--nv-border`.
- Strong border: 1px solid `--nv-border-strong`.
- Focus: 2px visible outline with 2px offset; do not remove browser focus without replacement.
- Elevation 0: no shadow; rely on spacing/border.
- Elevation 1: `0 1px 3px rgba(25, 18, 32, .06)`.
- Elevation 2: `0 6px 18px rgba(25, 18, 32, .08)`.
- Elevation 3: `0 14px 36px rgba(25, 18, 32, .12)`.
- Elevation 4: `0 24px 64px rgba(25, 18, 32, .16)`; overlays only.
Shadows should be soft and low-chroma. No neon glow.

## Motion tokens

- instant: 0ms (reduced motion / immediate state).
- fast: 120ms.
- standard: 180ms.
- deliberate: 240ms.
- spatial: 320ms.
- easing-standard: `cubic-bezier(.2, .8, .2, 1)`.
- easing-enter: `cubic-bezier(.16, 1, .3, 1)`.
- easing-exit: `cubic-bezier(.4, 0, 1, 1)`.

## Z-index scale

| Layer | Value | Examples |
|---|---:|---|
| base | 0 | content |
| raised | 10 | sticky table header |
| dropdown | 20 | menus, popovers |
| sticky | 30 | sticky app header |
| overlay | 40 | backdrop |
| modal | 50 | modal |
| toast | 60 | notifications |
| critical | 70 | blocking system alert |

Use the smallest layer that solves the stacking need. Avoid arbitrary z-index escalation.

## CSS implementation rule

Prefer semantic CSS custom properties and existing project conventions. If the project uses a token file or theme provider, extend it rather than duplicating these definitions. Never introduce a new CSS framework solely to consume the tokens.
