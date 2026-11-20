---
name: motion-design
description: Designs and implements purposeful NOVENTIX motion, transitions, micro-interactions, and animation while respecting performance and reduced-motion preferences.
---

# Motion Design

## Objective

Use motion to communicate state, hierarchy, causality, and spatial continuity.

## Workflow

1. Identify the state change or user action that motion should clarify.
2. Read the motion tokens and interaction standards.
3. Define trigger, duration, easing, direction, and reduced-motion alternative.
4. Prefer transform and opacity.
5. Implement in the existing animation approach; do not add an animation framework for trivial motion.
6. Check rapid repeated interaction, responsive layouts, and reduced-motion behavior.

## Quality rules

- No decorative animation without a purpose.
- No long entrance sequence that delays access to content.
- No excessive bounce, parallax, glow, or constant motion.
- Avoid layout shift and focus loss.
- Respect RTL direction and user expectations.
- Keep animation consistent across related components.

## Deliverable

List each motion added or changed, its trigger, approximate duration, purpose, reduced-motion behavior, and checks performed.
