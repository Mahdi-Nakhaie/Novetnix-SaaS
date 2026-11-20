# Motion Standards

## Motion philosophy

Motion should clarify cause and effect, communicate hierarchy, and make state changes legible. It must not be ornamental noise.

## Motion categories

- Micro-interaction: hover, press, focus, toggle (typically 100–180ms).
- State transition: tab switch, expand/collapse, toast (typically 160–240ms).
- Spatial transition: modal, drawer, page-level reveal (typically 220–320ms).
- Ambient motion: rare, slow, nonessential, and paused for reduced motion.

Use the motion tokens in `DESIGN-TOKENS.md`.

## Rules

- Animate opacity and transform where possible.
- Avoid animating layout properties that trigger expensive reflow unless necessary.
- Keep motion direction consistent with the spatial relationship and RTL context.
- Do not animate every element independently on page load.
- Stagger only related items and keep the total sequence short.
- Avoid bounce/elastic motion in serious product workflows.
- Do not delay user actions until decorative motion finishes.
- Respect reduced-motion preferences.

## Motion QA

Test:
- first render
- hover/focus/pressed
- loading to success/error
- modal open/close
- responsive layout
- reduced-motion mode
- repeated rapid interaction
No animation should cause layout shift, lost focus, accidental clicks, or unreadable content.
