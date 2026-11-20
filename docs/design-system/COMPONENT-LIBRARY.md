# Component Library Standards

This is the behavioral and visual contract for shared UI components. Reuse existing components when they meet the contract; do not create duplicate variants unnecessarily.

## Buttons

Variants:
- Primary: solid brand purple; one dominant action per visual region.
- Secondary: neutral surface with border.
- Tertiary/Ghost: low visual weight for supporting actions.
- Destructive: semantic danger treatment; explicit confirmation for irreversible actions.
- Link: text action, visually distinct from body copy.

Sizes:
- Small: 32px minimum height, compact contexts.
- Medium: 40px minimum height, default.
- Large: 48px minimum height, high-emphasis action.

Rules:
- Include clear hover, active, focus-visible, disabled, and loading states.
- Keep label stable during loading where possible; prevent duplicate submissions.
- Icon-only buttons require accessible names and a usable hit target (prefer 40–44px).
- Do not use multiple primary buttons side-by-side unless the task genuinely requires equal-priority actions.

## Cards

Families:
1. Standard content card: neutral surface, 1px border, 12–16px radius, 16–24px padding.
2. Interactive card: entire card clickable only when its semantics are clear; show hover/focus affordance.
3. Metric card: label, value, optional trend/context; never invent metrics.
4. Feature/hero card: stronger hierarchy and selective brand accent.
5. Locked/upgrade card: transparent explanation of restriction and upgrade path; do not rely on blur alone to enforce access.

Cards must have consistent internal alignment and avoid nested-card overload. Do not make every card float with a heavy shadow.

## Inputs and forms

- Persistent visible labels; placeholders are examples, not labels.
- Help text and validation errors are adjacent to the relevant field.
- Required/optional status is explicit when ambiguity matters.
- Validate on blur or submit according to existing product conventions; avoid aggressive error messages while the user is typing.
- Preserve entered data after validation failure.
- Keyboard navigation and focus order must be logical.
- Error state uses semantic danger color plus explanatory text.

## Badges and status pills

Use only for concise classification or status. Examples: فعال، در انتظار، تکمیل‌شده، قفل‌شده.
- Prefer neutral by default.
- Semantic colors only for meaningful status.
- Do not use badges as decorative section labels.
- Avoid stacking many badges on a single card.

## Tables and lists

- Clear header hierarchy and alignment.
- Numeric values align consistently; use tabular numerals when appropriate.
- Row hover is subtle and must not imply clickability if rows are not interactive.
- Sort controls expose current sort state.
- Empty state explains what belongs here and offers a relevant action when one exists.
- On mobile, preserve essential information and interaction.

## Navigation

- Current location is visually clear using more than color alone where feasible.
- Labels are concise and predictable.
- Group items by user mental model, not internal database structure.
- Avoid duplicate destinations and ambiguous labels.
- Preserve existing route semantics.

## Dialogs, modals, popovers, tooltips

Modal:
- Use for focused tasks requiring attention; not for every small interaction.
- Clear title, concise context, primary and secondary action.
- Escape closes unless the action is in a critical non-dismissible state; focus is trapped and restored.
- Backdrop and layering follow z-index tokens.

Popover:
- Anchored to trigger, closes on outside click/Escape where appropriate.
- Must remain within viewport and not obscure essential context.

Tooltip:
- Supplementary, never the only place for essential instructions.
- Keyboard-accessible equivalent required.
- Avoid long paragraphs inside tooltips.

Toast:
- For brief non-blocking feedback. Critical errors should remain visible in context.
- Do not report success before server confirmation.

## Tabs, accordions, segmented controls

- Selected state is explicit and keyboard-operable.
- Tabs switch peer content regions; do not use tabs as decorative navigation.
- Accordions preserve state only where product behavior expects it.
- Segmented controls are for a small set of mutually exclusive options.

## Progress indicators

- Show meaningful progress with labels or values when useful.
- Distinguish determinate from indeterminate progress.
- Do not imply progress when no measurable process exists.
- Use accessible labels and announce important updates appropriately.

## Charts and data visualization

- Use charts only when they improve interpretation over a number or table.
- Every chart needs a clear title/context, readable axes/labels, units, and a useful empty state.
- Never invent data or silently fill missing values.
- Use accessible summaries or tables for key values.
- Use a consistent series palette: brand purple primary; slate secondary; gold highlight; semantic colors only for semantic states.
- Avoid 3D charts: perspective distorts quantitative comparison. 3D may be used for decorative result objects, not data encoding.
- Keep gridlines subtle; remove unnecessary chart chrome.

## Icons

- Use one consistent icon family already present in the project.
- Do not mix filled and outline styles arbitrarily.
- Icons support labels; they rarely replace labels.
- Decorative icons are hidden from assistive technology.
- Never invent icon glyphs or use emoji as a substitute for core product iconography.

## Skeletons and empty states

- Skeletons should match the geometry of the expected content and avoid flashing.
- Empty states must be truthful, explain why the area is empty when known, and show a next action only if one exists.
- Never populate empty states with fake records to make the interface look busy.
