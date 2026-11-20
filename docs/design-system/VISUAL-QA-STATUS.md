# Visual Browser QA — NOVENTIX status

Capability level for this repository/environment: **STATIC_QA_ONLY**.

## What was actually discovered

| Check | Result |
|---|---|
| `playwright.config.*` / Cypress config in the repository | none |
| `playwright` / `@playwright/test` / `puppeteer` in `package-lock.json` | none |
| Documented browser test scripts in `tools/` | none |
| Browser automation tools exposed to the agent | none |
| A `chromium` binary on the PATH | present |
| Non-browser test runner | `tools/tests/run.sh`, `tools/test_articles.py`, PHP acceptance suites |

## Why the binary is not used

This environment forbids browser automation outright — Chrome, Chromium,
Playwright, Puppeteer, Selenium, CDP and every equivalent wrapper — including
for screenshots, E2E and visual inspection. The binary being present does not
grant permission to drive it. No browser dependency was added, and no
screenshot is produced by the agent.

## What that means for reports

- No screenshot may be claimed, and no viewport (360/768/1024/1440) may be
  reported as visually tested by the agent.
- Rendered-HTML evidence is legitimate: fetch the real route over HTTP and
  inspect the served markup, versioned asset URLs and response codes.
- Every visual dimension not covered by such a check is `NOT VERIFIED`.

## The way to get real visual evidence

Open the deployed routes in a normal browser yourself at 360, 768, 1024 and
1440px and compare against `docs/design-system/`. Any defect found that way can
be fed back as a concrete, reproducible bug.
