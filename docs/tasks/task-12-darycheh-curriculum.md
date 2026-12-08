# Darecheh — curriculum rewrite (data and machine learning)

## What existed before

The section had one engine-1 simulation and fourteen engine-2 scenarios built
around service-desk and operations situations (a wrong shipment, a login bug, a
vendor decision, an outage). The difficulty split was 5/7/3, so most of the
catalogue sat at the top two tiers and a learner met advanced material before
the basics. The title, the eight-step journey, the rubric and the persistence
layer were already sound; the content was simply about the wrong subject.

## What changed

The fourteen scenarios were replaced by fifteen new ones, and the catalogue now
lists exactly those fifteen. Every scenario keeps the same declarative contract
(ten steps, eight-step journey, per-option score and feedback, derived rubric,
two transfer bundles, three hints, skill assessment) so the engine, the
persistence layer, the idempotency rules and the ownership checks are unchanged.

The curriculum is ten foundation, three intermediate and two advanced
scenarios, in file order:

| # | Key | Tier | Situation |
|---|-----|------|-----------|
| 01 | sales-csv-cleanup | 1 | a sales file with duplicates and missing values |
| 02 | vague-question | 1 | turning "sales are down" into a measurable question |
| 03 | chart-misread | 1 | a truncated axis that overstates a small change |
| 04 | baseline-first | 1 | a forecast score with no baseline |
| 05 | train-test-leak | 1 | 94% in validation, 61% in production |
| 06 | accuracy-mirage | 1 | 98% accuracy and no fraud caught |
| 07 | data-privacy-share | 1 | a dataset for a partner, and what may not leave |
| 08 | error-triage | 1 | the model started failing; retrain later |
| 09 | model-selection | 1 | three models, one decision |
| 10 | deployment-rollout | 1 | shipping a model without shipping its risk |
| 11 | overfitting-tradeoff | 2 | 99% on training, 72% on new customers |
| 12 | drift-monitor | 2 | input shift, relationship shift or a new target |
| 13 | experiment-design | 2 | an A/B result that proves nothing |
| 14 | pipeline-handoff | 3 | handing a model to another team |
| 15 | ethics-stakeholders | 3 | conflicting metrics and who owns the decision |

Every card carries a title, a motivating summary, a context paragraph, five
objectives, a skill assessment, three hints, two transfer bundles, and the ten
steps. Option labels are unique across the catalogue, every scoring option has
a written reason, and each scenario ends on a report step rather than a fixed
verdict.

## Catalogue and releases

`dr_available_scenarios()` now lists only the built-in curriculum. A release for
a scenario outside that set stays in the database — the five engine-1 attempts
and the earlier engine-2 attempt still resolve through their own `release_id` —
but it is no longer offered as a new start, and `dr_start` refuses it with 409.
`tools/publish_darycheh.php` publishes the missing releases and retires any
available release that is not the current built-in version, so the catalogue and
the database cannot drift apart.

## Tests

- `tools/validate_darycheh.php` — every definition passes the runtime contract;
  the count is fifteen and the split is 10/3/2.
- `tools/tests/tests-darycheh-content.php` (new, 188 checks) — catalogue shape,
  unique titles, summaries and option labels, the full ten steps, the domain
  vocabulary, every scoring option's reason, and the report ending.
- `tools/tests/tests-darycheh.php` — all fifteen scenarios walk the optimal
  path to 100% and an independent summary; the weak path, the retry gate, the
  duplicate/unknown-option rejection, idempotency, ownership and the engine-1
  regression all pass.
- `tools/tests/tests-darycheh-render.php` — the landing page renders fifteen
  cards and all three tiers; the stage, feedback and toast surfaces render.
- `tools/tests/run.sh` registers the content suite; a suite with no database
  variable now runs without building one.

## Production

Deployed 2026-12-08 15:46 UTC. Backup `darycheh-20261208-154650.tar.gz` and
`noventix-20261208-154650.sqlite`. The publisher added fifteen `3.0` releases
and retired the fourteen `2.0` ones; the engine-1 release is untouched. Read-only
verification on the deployed database: the catalogue lists exactly fifteen cards
with the 10/3/2 split, the landing page renders fifteen cards and three tiers,
and every stored attempt still renders through its own release. `/`,
`/courses`, `/login` return 200 and `/dashboard/darycheh` redirects a guest to
login; no PHP warning and no new 5xx.

## Not verified

Browser automation is prohibited here, so the visual result was not observed in
a browser. The evidence is the rendered markup, the content contract and the
full walk of every scenario through the real engine.
