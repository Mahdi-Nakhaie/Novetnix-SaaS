---
name: interactive-ui-engineering
description: Engineers robust, accessible NOVENTIX UI components and interactions, including async states, dialogs, filters, forms, and purposeful interactive 3D.
---

# Interactive UI Engineering

## Objective

Build interactions that are reliable, accessible, responsive, and consistent with the Design System.

## Workflow

1. Identify user intent, trigger, state transitions, data dependencies, and failure cases.
2. Inspect existing component patterns and application architecture.
3. Read interaction, component, RTL/accessibility, responsive, and 3D standards as relevant.
4. Implement using the existing framework and state-management conventions.
5. Keep business rules and authorization on the server where required.
6. Handle loading, success, empty, disabled, and error states.
7. Ensure keyboard, pointer, and touch operation.
8. Test repeated actions, rapid input, network failure, and refresh/navigation behavior where relevant.

## Async and data rules

- Do not expose secrets or privileged data in client code.
- Do not trust client-submitted price, role, entitlement, score, or authorization state.
- Prevent duplicate submissions for consequential actions.
- Show success only after authoritative confirmation.
- Preserve user input on recoverable failures.
- Do not use fake responses in production paths.

## 3D interaction

Use only when interaction adds real meaning. Provide static fallback, keyboard/touch alternatives where feasible, reduced-motion behavior, and performance-aware loading. Never make core functionality depend on a 3D canvas.

## Acceptance

A user can understand what is interactive, operate it with supported input methods, receive accurate feedback, recover from errors, and complete the task without relying on decorative motion.
