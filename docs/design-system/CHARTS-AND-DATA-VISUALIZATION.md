# Charts and Data Visualization

## Purpose

Charts should help users understand progress, performance, usage, or comparisons. A chart is not decoration.

## Selection guidance

- Trend over time: line chart.
- Compare categories: horizontal/vertical bar chart.
- Part-to-whole: stacked bar or a simple proportion; pie/donut only for a small number of categories.
- Distribution: histogram/box plot where the data and audience justify it.
- Exact values: table or metric list, not a chart.

## Visual rules

- Purple is the primary series.
- Slate is secondary.
- Gold highlights one meaningful comparison or milestone.
- Semantic red/green is reserved for actual negative/positive states.
- Avoid gradients, 3D chart extrusion, perspective, excessive labels, and decorative axes.
- Axis labels, units, time range, and aggregation method must be clear.
- Do not truncate axes in a way that exaggerates differences.
- Use consistent scales when comparing similar charts.
- Provide a text summary or accessible data representation.

## Data integrity

- Bind to real backend data and preserve units.
- Distinguish zero from missing/null.
- State the selected time period.
- Explain when data is unavailable or insufficient.
- Never manufacture a trend, percentage, completion value, or benchmark.
- Avoid implying causality from correlation.

## Dashboard metric cards

Each metric should answer:
1. What is measured?
2. What is the value and unit?
3. What period or scope does it cover?
4. What context makes it interpretable?

Trend arrows require a valid comparison period. Do not show a trend if the baseline is absent.
