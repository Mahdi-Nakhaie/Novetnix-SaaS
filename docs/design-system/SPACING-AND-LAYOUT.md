# Spacing and Layout

## Base spacing scale

Use a 4px base unit. Values are preferred steps, not a license to add arbitrary offsets.

| Token | Value | Typical use |
|---|---:|---|
| space-0 | 0 | reset |
| space-1 | 4px | icon/text micro-gap |
| space-2 | 8px | compact control internals |
| space-3 | 12px | field groups, compact card gaps |
| space-4 | 16px | default component padding |
| space-5 | 20px | medium card padding |
| space-6 | 24px | section/card spacing |
| space-8 | 32px | major group separation |
| space-10 | 40px | page section separation |
| space-12 | 48px | large section separation |
| space-16 | 64px | hero/major layout separation |
| space-20 | 80px | rare landing-page spacing |

## Layout principles

- Establish a consistent content grid and align page title, filters, cards, and tables to it.
- Use a centered max-width container where the information architecture benefits from it; workspace/IDE surfaces may use the full available width.
- Avoid horizontal overflow at all supported widths.
- Keep a stable sidebar width and content gutter in desktop app shells; use the existing product shell when available.
- Use CSS Grid for card collections and complex dashboard layouts; Flexbox for one-dimensional alignment.
- Avoid fixed heights for text-heavy cards. Use min-height only when alignment requires it.
- Do not use absolute positioning for primary layout.
- Content should determine height; truncation must preserve access to the full content.

## Suggested page gutters

| Viewport | Page gutter |
|---|---:|
| Small mobile ≤ 480px | 16px |
| Large mobile / small tablet 481–767px | 20px |
| Tablet 768–1023px | 24px |
| Desktop 1024–1439px | 28–32px |
| Wide ≥ 1440px | 36–40px |

## Component internal spacing

- Standard card: 20–24px desktop; 16px mobile.
- Compact card: 16px desktop; 12px mobile.
- Form field vertical gap: 16–20px.
- Label to input: 6–8px.
- Button horizontal padding: 16–20px; vertical padding 10–12px for standard size.
- Table cell: 12–16px vertical and 16px horizontal, tuned for density.
- Modal: 24–32px desktop, 16–20px mobile.

## Responsive behavior

- Mobile-first implementation; no desktop-only interactions.
- Collapse navigation intentionally; do not simply squeeze desktop sidebar.
- Convert multi-column layouts to one column when content becomes cramped.
- Preserve reading order and primary CTA visibility.
- Tables should use a deliberate responsive strategy: horizontal scroll with clear affordance, prioritized columns, or stacked row cards. Do not silently hide critical data.
- At 320px width, essential content and actions must remain usable.
