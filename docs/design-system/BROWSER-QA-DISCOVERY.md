# Browser QA Discovery — Current status: UNKNOWN

Do not assume browser automation is installed. Use this discovery sequence from the NOVENTIX repository root.

## 1. Inspect existing project support

Check for:
- `playwright.config.*`
- `@playwright/test` or `playwright` in package manifests/lockfiles
- existing Cypress configuration
- documented browser test scripts
- browser MCP tools exposed to Claude Code
- screenshot capture tools already configured

Use existing tooling first.

## 2. Report one capability level

| Level | Meaning | Permitted claim |
|---|---|---|
| BROWSER_QA_AVAILABLE | Can open the running page, interact, inspect, and capture screenshots | Browser QA may be reported for tested routes/states |
| SCREENSHOT_ONLY | Can capture rendered screenshots but interaction testing is unavailable | Visual screenshot inspection only |
| STATIC_QA_ONLY | Can inspect source and run non-browser tests | No visual browser QA claim |
| BLOCKED | App cannot be run or inspected adequately | QA blocked; list blocker |

## 3. If Playwright is not installed

Do not immediately install it. First:
1. Check whether an existing browser MCP or CI browser environment is available.
2. Check whether the user wants a dependency added.
3. If approved, choose a compatible Playwright setup based on the actual app stack and CI environment.
4. Keep setup changes isolated and document the dependency and commands.

Do not add a browser dependency just to claim QA. If unavailable, continue with source-level checks and clearly label the limitation.

## 4. Minimum browser validation plan

When supported, test the target route at:
- 360px
- 768px
- 1024px
- 1440px

Check:
- no unintended horizontal overflow;
- page title, navigation, content grid, cards, forms, tables, and overlays;
- primary user journey;
- hover/focus/disabled/loading/error states where applicable;
- console errors and failed network requests when visible to the tool;
- Persian RTL and mixed Latin content;
- reduced-motion preference.

Capture screenshots with descriptive names such as `route-desktop-1440.png` only when the screenshot tool actually creates those files. Report their real paths.
