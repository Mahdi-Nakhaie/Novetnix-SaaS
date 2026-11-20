# Responsive Standards

## Breakpoint guidance

Use existing project breakpoints if established. Otherwise use these as starting points:

- `sm`: 480px
- `md`: 768px
- `lg`: 1024px
- `xl`: 1280px
- `2xl`: 1440px

Breakpoints should be content-driven, not applied mechanically to every component.

## Validation widths

At minimum, validate:
- 360px mobile
- 390px mobile
- 768px tablet
- 1024px compact desktop
- 1440px desktop

When the browser tool permits, also test 320px for overflow and 1920px for excessive stretching.

## Layout behavior

- Navigation collapses to a mobile pattern with accessible open/close behavior.
- Multi-column cards reduce columns before text becomes cramped.
- Forms remain single-column unless a paired layout is clearly usable.
- Modals become viewport-aware sheets/dialogs on narrow screens.
- Tables use a deliberate mobile strategy.
- Fixed/sticky elements must not cover focused controls or page content.
- Do not use tiny font sizes to force content to fit.

## Responsive acceptance

- No unintended horizontal page overflow.
- Primary action remains discoverable.
- Text does not clip or overlap.
- Tap targets remain usable.
- Content order remains logical.
- 3D scenes have a lightweight fallback or are disabled where necessary.
