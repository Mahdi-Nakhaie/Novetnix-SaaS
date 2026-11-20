---
name: pixel-perfect-redesign
description: Implements a high-fidelity NOVENTIX page redesign from the authoritative Design System while preserving real product behavior, architecture, and responsive usability.
---

# Pixel-Perfect Redesign

## Objective

Deliver the requested page redesign in the actual codebase with close adherence to the NOVENTIX Design System. “Pixel-perfect” means measured, evidence-based alignment—not a guarantee of mathematically identical rendering across all devices.

## Workflow

1. Identify target route, page component, styles, data source, and shared components.
2. Read relevant Design System files: brand foundations, tokens, typography, spacing, component library, RTL, responsive, and governance.
3. Inspect the current rendered page if browser tooling is available. Otherwise state that visual baseline is unavailable.
4. Identify the page hierarchy and existing user journeys before changing layout.
5. Implement the new visual hierarchy and responsive layout.
6. Reuse shared components/tokens; avoid parallel styling systems.
7. Preserve all current functional controls, permissions, routes, data, and server behavior.
8. Add missing UI states only when relevant and supported by real product behavior.
9. Run focused tests and browser QA when available.
10. Fix the defects found and provide a concise evidence-based report.

## Fidelity checks

- Alignment and consistent page gutters.
- Typography scale, weights, line heights, and Persian font rendering.
- Component dimensions, padding, gaps, radii, borders, and elevation.
- Clear visual hierarchy and CTA priority.
- Consistent icon family and semantic use.
- Responsive behavior and no unintended overflow.
- Loading, empty, error, success, disabled, and selected states where relevant.

## Rules

- Do not replace real data with static mock content.
- Do not remove a feature because it complicates the redesign.
- Do not redesign unrelated pages.
- Do not introduce arbitrary gradients, neon, heavy glass effects, or decorative 3D.
- Use 3D only when it has a clear semantic or brand purpose.
- Do not claim “pixel perfect” without screenshot comparison and measured checks.
