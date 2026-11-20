# Design Governance

## Single source of truth

This directory is the authoritative NOVENTIX Design System. All Master and specialist skills must defer to it.

## Change control

When changing a token or shared standard:
1. Identify the reason and affected components/pages.
2. Search for current usage in the repository.
3. Update the relevant design-system document.
4. Update implementation tokens/components.
5. Check affected consumers for regressions.
6. Record the change in the task report.

Do not silently create local exceptions. If a page genuinely needs an exception, document its scope and rationale.

## Existing repository wins on architecture

The Design System governs visual and interaction quality, not backend architecture. Preserve current stack, routing, server-side authorization, data model, and security boundaries.

## Component governance

- Reuse existing components when appropriate.
- Promote a component to shared status only when it has multiple real consumers or a clear system-level role.
- Avoid premature abstraction.
- Keep component APIs semantic and accessible.
- Document variants and states.

## Design debt

Record recurring inconsistencies rather than patching each page independently. Prioritize:
1. Accessibility or security-affecting issues.
2. Broken layout/responsive behavior.
3. Inconsistent shared components/tokens.
4. Visual polish.

## Evidence and quality

A design task report must state what was actually verified. A screenshot is evidence of a rendered state, not proof of every interaction. A passing unit test is not proof of visual quality.
