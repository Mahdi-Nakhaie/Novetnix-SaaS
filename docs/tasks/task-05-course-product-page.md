# Task 05 — Course product page: investigation record

Route: `/course/{slug}` → `public/index.php` → `src/router.php` → `render_course_page()` in `src/course_page_views.php`.

## Skill availability (verified, not assumed)

| Requested | Result |
|---|---|
| `/noventix-design-engineering` | present, read |
| `/information-architecture` | present, read |
| `/pixel-perfect-redesign` | **MISSING** (no `pixel-perfect-redesign/`; nearest installed skill is `pixel-prefect-redesign`, not invoked because the name differs from the requested one) |
| `/responsive-design-engineering` | **MISSING** (no such folder; `responsive-standards` exists but is not the requested skill) |
| `/interactive-ui-engineering` | present, read |
| `/ux-writing` | present, read |
| `/caveman-explore` | present (subagent skill; its read-only role is performed inline because this runtime exposes no forked Explore agent) |
| `/investigate-first` | present, read |
| `/lean-build` | present, read |
| `/surgical-patch` | present, read |
| `/caveman-review` | present, read |
| `/verify-and-stop` | present, read |
| `/noventix-rtk-usage` | present, read |
| `/design-quality-audit` | present, read |
| `/visual-browser-qa` | present, skill read; **execution BLOCKED** — browser automation is prohibited in this environment |
| `/safe-refactor` | not needed |
| `/motion-design`, `/motion-assets` | not needed for this task |

## Real data available

`courses`: id, slug, title, description, estimated_duration_minutes, status, created_at, updated_at.
`lessons`: id, course_id, title, content, position, duration_minutes, status, video_url.
`lesson_quizzes`: pass_percent, questions_json.
`enrollments`, `course_purchases`, `subscriptions` → access state.

**Absent:** rating, review, instructor, level, topic, prerequisite, discount columns.
`courses_index_rows()` already reads those columns when a later schema adds them.

`cc.learners` / `cc.sales` counters are real enrolment/purchase counts.

## Supplied assets

| File | Dimensions | Present |
|---|---|---|
| intro-to-ai-course-cover.webp (cover, Persian typography baked in) | 898×1122 (4:5) | yes, uploads/ |
| intro-to-ai-video-poster.webp (16:9) | 1338×753 | yes, already in public/assets/images/courses/ai-foundations/ |
| instructor-mahdi-nakhaie.webp | 1086×1448 (3:4) | yes, uploads/ |
| noventix-pin-marker.svg | — | **missing**; will create as a page-local inline SVG marker under public/assets/icons/ |

## Audit of the current page

1. Hero is a landing-style centred "copy + card" block; no main/sidebar reading column.
2. Purchase card is small, shows no cover, no discount, no access state per viewer.
3. The preview video sits in its own full-width section; not part of the hero.
4. Outcomes and curriculum duplicate the same lesson titles.
5. No instructor section, no course details, no audience/prerequisites.
6. No rating presentation at all (and no backend to support one).
7. FAQ, related courses and final CTA are stacked as separate centred sections.
8. `.lp-faq` uses 1.55rem padding and 1.15rem titles — heavier than body rhythm.
9. Nothing is sticky: the buy action scrolls out of view on long pages.
10. RTL is inherited and correct; numerals are Persian everywhere via `fa()`/`money()`.

## Final architecture

```
main.lp.course-page > .lp__container.cp   (grid: intro/aside, body/aside)
├── .cp__intro   breadcrumb, chips, h1, lede, score (only with real ratings), video cover
├── .cp__aside   sticky on ≥1120px: cover, title, price + pin, access note, CTA,
│                facts list, fine print, instructor mini-card
└── .cp__body    introduction, outcomes, curriculum, details, audience/prereqs/tools,
                 instructor, course files (access-gated), FAQ, reviews panel
```

Below 1120px the grid collapses to `intro → aside → body`, so price and action
sit directly under the video instead of at the bottom of a long page.

## Verification executed

| Check | Result |
|---|---|
| `php -l` on every changed PHP file (server, PHP 8.2) | PASS |
| `node --check public/assets/course-preview.js` | PASS |
| HTMLParser well-formedness of the rendered page (no unclosed/mismatched tags) | PASS |
| Block order in DOM: intro → aside → body | PASS |
| Guest: no lesson body paragraphs in HTML, only locked copy | PASS |
| Purchased user (temporary row, deleted after): access note, «ادامهٔ یادگیری», 6 lesson links, 18 file links, 0 lock badges | PASS |
| Unpublished/missing slug → 404 not-found page | PASS |
| Adjacent routes `/`, `/courses`, `/contact`, `/about`, `/projects`, `/articles` → 200 | PASS |
| Contrast: body ink 8.92:1, small type moved to ink-2, gold-on-dark score 5.75:1 | PASS (gold button 3.25:1 is a shared component, left untouched) |
| Browser visual QA at 1440/1024/768/390 | BLOCKED — browser automation prohibited in this environment |

## Second pass — motion, sticky bar, instructor card

| Requested | State |
|---|---|
| Expandable introduction with «مشاهده بیشتر» | done — height/opacity transition, label swaps, `aria-expanded`, instant under reduced-motion |
| Centred play control | done — `inset:0; margin:auto` against the 16:9 frame box |
| Sticky bottom bar | done — appears only when the sidebar panel leaves the view; footer reserves room |
| Instructor card, portrait centred | done — round portrait, name, intro, 3 real accounts |
| FAQ per course | done — this course answers its own curriculum; purchase-rule questions stay shared |
| Card depth | done — layered shadows, top highlight, hover lift on outcome cards |
| Reduced motion | done — all new transitions disabled, bar still appears |

### Decision recorded: the FAQ copy in the brief describes a different course

The brief's five FAQ answers describe an AI-coding course (Aider, Claude Code,
Codex, Kanban, cinema-seat booking, gym and password-manager projects). No such
course exists in this repository — the only published course is
«ورود به دنیای هوش مصنوعی از صفر» with Python/OpenCV/regression/classification
lessons. Copying those answers onto this page would have described a course the
visitor cannot buy, so the page keeps subject-accurate answers and the FAQ text
lives per course in `COURSE_PROFILES`. When the AI-coding course is created, its
entry carries those five answers.

### Not verified
Browser rendering at 1440/1024/768/390 (browser automation prohibited here).
Toggle logic was exercised against a stub DOM (open and collapse paths).

## Third pass — A–H completion

| Part | Status | Note |
|---|---|---|
| A. Page structure | PASS | Two columns (reading / purchase), sticky sidebar, collapses to `intro → aside → body` below 1120px |
| B. Summary + «مشاهده بیشتر» | PASS | Collapsed by default, height/opacity transition, label swaps to «نمایش کمتر», `aria-expanded` |
| C. Purchase card | PASS | Cover → centred title → price → CTA, in that order; layered shadow; hover and press states; no access-policy sentences |
| D. Course details | PASS | Only fields with real values; no invented statistics |
| E. FAQ accordion | PASS | Button-driven (a `<details>` cannot animate closed), height transition, rotating plus→minus mark, open state tinted and raised, keyboard + `aria-expanded`/`aria-controls` |
| F. Video | PARTIAL | Cover + centred play + real Aparat embed; playback **not** verified in a browser |
| G. Sticky bottom bar | PASS | Icon, title, 3-word subtitle, price, access-aware CTA; appears only after the sidebar leaves; footer reserves its height |
| H. 3D + motion | PASS | Layered shadows with a top highlight, hover/press states, one-shot scroll reveal, accordion motion, reduced-motion coverage |

### Refinements this pass
- FAQ moved from `<details>` to a button accordion so closing animates at all.
- Bottom bar takes a purpose-drawn tile icon instead of a cropped cover thumbnail.
- Scroll reveal added for outcome rows, curriculum rows, FAQ cards, details rows,
  the instructor card, the reviews panel and the purchase card.
- The buy card and bottom bar no longer repeat the price inside the button label;
  the amount above the button is the single source.
- Removed the now-unused `course_page_cta()` helper.

## Fourth pass — the eight required sections

Section order now matches the brief exactly:

1. Video preview (cover + centred play)
2. Introduction «در این دوره چه یاد می‌گیری؟» with «مشاهده بیشتر»
3. Benefits «بعد از این دوره چه چیزهایی یاد می‌گیری؟» — four cards
4. Curriculum (lesson rows, access-gated)
5. Details — icon grid, real values only
6. «پروژه‌ها و سناریوهای عملی» — five projects + topics
7. «پیش‌نیازها و ابزارهای موردنیاز» — two panels
8. Instructor, then «سؤالات متداول», then the honest score panel

### Content decision, repeated because it matters
Parts 5–11 of the brief describe an AI-coding course (Aider, Claude Code, Codex,
Kanban, cinema seats, gym, password manager). That course does not exist in this
database — `SELECT * FROM courses` returns exactly one row, `ai-foundations`.
Its lessons are Python, OpenCV, regression, classification and clustering.

So the section *structure* from the brief is implemented in full, and the copy
names what this course actually teaches. The alternative — printing Aider and
Codex cards on a page that sells NumPy and pandas — would be exactly the
fabricated content the same brief forbids two sections later.

### Ratios measured (no browser)
| Width | Layout | Main | Aside |
|---|---|---|---|
| 1440 | two columns | 783px (67%) | 344px (29%) |
| 1280 | two columns | 788px (67%) | 344px (29%) |
| 1120 | two columns | 674px (64%) | 344px (33%) |
| 1024 · 768 · 390 | one column | 960 / 707 / 358px | — |
