---
name: visual-browser-qa
description: Opens the running NOVENTIX application in an available browser, inspects real rendered pages and responsive states, captures screenshots, and reports visual defects. Use for browser-based visual validation or before/after comparison.
---

# Visual Browser QA

## Objective

Evaluate the actual rendered application—not just source code—using available browser tooling.

## Procedure

1. Read relevant Design System standards and identify the target route.
2. Discover available browser capabilities:
   - browser MCP tools already exposed to the agent;
   - Playwright installed in the repository or environment;
   - existing browser test scripts;
   - screenshot tooling.
3. Do not assume availability. Do not fabricate access.
4. Start the app using the documented project command, only if safe and feasible.
5. Open the exact route and wait for the page to settle.
6. Inspect console errors, failed requests, overflow, missing assets, and obvious runtime failures where tooling exposes them.
7. Capture screenshots at 360, 768, 1024, and 1440px when possible.
8. Inspect primary interaction paths: navigation, forms, dropdowns, dialogs, tabs, filters, and relevant page-specific controls.
9. Compare against the Design System and task acceptance criteria.
10. Report defects with severity, viewport, reproduction steps, and evidence.

## Defect severity

- Critical: blocks core task, exposes protected data, or causes severe functional failure.
- High: major content/action inaccessible, serious responsive breakage, or important interaction broken.
- Medium: clear visual inconsistency, confusing state, or moderate usability issue.
- Low: minor alignment, polish, or non-blocking visual issue.

## Required output

State capability level (`BROWSER_QA_AVAILABLE`, `SCREENSHOT_ONLY`, `STATIC_QA_ONLY`, `BLOCKED`), routes tested, viewport sizes, interactions tested, screenshot paths/locations if genuinely created, defects, and untested areas.

## Hard rules

- Never claim visual inspection without opening the rendered page.
- Never invent screenshot paths.
- Never claim a viewport was tested if it was not.
- If browser support is absent, provide the exact missing capability and continue with static checks only when useful.
- Do not install dependencies without approval if doing so changes the project materially.
