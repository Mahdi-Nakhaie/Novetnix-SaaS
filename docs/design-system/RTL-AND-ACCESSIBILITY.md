# RTL, Localization, and Accessibility

## Persian-first interface

- Default product language is Persian and direction is RTL unless a route is explicitly English.
- Use `dir="rtl"` at the correct application/page boundary; do not reverse individual components unnecessarily.
- Prefer logical CSS properties: `margin-inline-start`, `padding-inline-end`, `inset-inline-start`, `border-inline-start`.
- Keep code, URLs, email addresses, phone numbers, and Latin identifiers directionally isolated with appropriate `dir="ltr"` or bidi isolation.
- Do not reverse icons whose meaning is not directional.
- Directional arrows should reflect actual navigation direction.
- Persian numerals versus Latin numerals must follow the existing product convention; do not mix formats randomly.
- Date, currency, and number formatting must follow locale and product rules.

## Accessibility baseline

Target WCAG 2.2 AA where applicable:
- Text contrast at least 4.5:1 for normal text and 3:1 for large text.
- Visible keyboard focus.
- Semantic headings and landmarks.
- Accessible names for controls.
- Form labels and programmatic error association.
- Keyboard-operable menus, dialogs, tabs, and custom controls.
- Status messages announced appropriately.
- No information conveyed by color alone.
- Meaningful alt text for informative images; empty alt for decorative images.
- Zoom/reflow without loss of essential functionality.

## Screen readers

- Use semantic HTML before ARIA.
- Do not add redundant ARIA roles to native elements.
- Ensure icon-only controls have accessible names.
- Use live regions sparingly for asynchronous updates.
- Keep heading order meaningful.

## Motion and sensory accessibility

- Respect reduced-motion preference.
- Avoid flashing or rapidly pulsing effects.
- Do not rely on animation or 3D interaction to reveal essential content.
