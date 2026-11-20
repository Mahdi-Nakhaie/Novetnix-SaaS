---
name: design-quality-audit
description: Performs a rigorous final audit of NOVENTIX UI quality across visual consistency, components, spacing, typography, motion, 3D, responsive behavior, accessibility, and functionality.
---

# Design Quality Audit

## Objective

Find and prioritize meaningful quality defects before a design task is declared complete.

## Audit dimensions

1. Brand consistency and use of the Design System.
2. Typography, hierarchy, Persian rendering, and readability.
3. Spacing, alignment, dimensions, and grid consistency.
4. Component consistency and interaction states.
5. Color contrast, borders, elevation, and visual noise.
6. Motion purpose, timing, reduced-motion support, and performance.
7. 3D purpose, fallback, accessibility, and performance.
8. RTL correctness and bidirectional text.
9. Responsive behavior and overflow.
10. Keyboard accessibility and semantic structure.
11. Functional integrity and truthful data states.
12. Regression risk to shared components and adjacent routes.

## Audit method

- Inspect the actual rendered page when browser capability exists.
- Capture evidence only when the tool genuinely supports it.
- Inspect source and run relevant checks where browser QA is unavailable.
- Compare against the exact relevant Design System standards.
- Record each issue with severity, location, impact, and recommended correction.
- Fix issues within the agreed scope when this is a delivery task; do not merely list them and stop.

## Severity

- Critical: security, data exposure, core journey blocked.
- High: major usability/accessibility/responsive failure.
- Medium: noticeable inconsistency or degraded workflow.
- Low: minor polish issue.

## Final gate

Return PASS only for dimensions actually checked. Use NOT VERIFIED for unavailable checks. A clean static test suite does not imply visual PASS.
