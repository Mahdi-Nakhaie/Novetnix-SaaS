# Interaction Standards

## State model

For each interactive component, define applicable states:
- default
- hover (pointer devices)
- focus-visible
- pressed/active
- selected
- disabled
- loading
- success
- error
- empty

Do not implement irrelevant states merely to satisfy a checklist.

## Feedback

- Acknowledge user actions promptly.
- Use optimistic UI only when rollback and error handling are correct.
- Never show a completed/success state before server confirmation for consequential operations.
- Prevent duplicate form submissions and duplicate payments.
- Preserve entered data after recoverable errors.

## Navigation and transitions

- Keep route changes predictable and preserve expected browser history behavior.
- Use transitions to support continuity, not to delay navigation.
- Do not intercept browser-native behavior without a strong reason.
- Preserve deep links and refresh behavior.

## Async operations

- Show a clear pending state for meaningful waits.
- Disable only controls that would create conflicting actions.
- Provide retry where safe.
- Distinguish network failure, validation failure, permission denial, and server failure.
- Do not expose internal stack traces or sensitive backend details to users.

## Keyboard and touch

- All core actions must be keyboard accessible.
- Visible focus indication is mandatory.
- Hit targets should generally be at least 40×40px; aim for 44×44px on touch.
- Do not use hover as the only way to reveal actions.
- Maintain logical focus order and return focus after closing overlays.

## Reduced motion

Honor `prefers-reduced-motion: reduce`. Replace spatial movement with immediate or minimal state changes. Never make comprehension depend on animation.
