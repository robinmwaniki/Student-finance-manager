# Dashboard trends, comparisons and forecasts

The dashboard is scoped to the signed-in user's finance records. Select any valid calendar month with the month picker; all monthly summaries, charts, comparisons and budget alerts follow that selection.

## Actual monthly figures

- Income, expenses and savings are summed from their transaction dates within the selected calendar month.
- Budget is the sum of budget limits for that month.
- Available balance follows the application's existing definition: income minus expenses minus savings contributions.
- Expense categories are grouped by exact category name.
- Daily chart series include every day in the selected month, including zero-activity days.
- Recent activity combines the user's latest income, expense and savings entries.

## Month comparison

Each metric compares the selected month with the immediately preceding calendar month. Absolute and percentage changes are displayed. When the prior month is zero, percentage change is undefined: the dashboard displays a no-baseline label rather than dividing by zero. If both months are zero, the calculated percentage is zero.

## Cash-flow estimate

The estimate for the month after the selected month is a simple arithmetic average of the three complete calendar months immediately preceding the selected month. Zero-activity months are included. The forecast separately estimates income, expenses and savings; estimated net balance is income minus estimated expenses and savings.

This is a transparent baseline, not a predictive model. It does not account for seasonality, growth, inflation, planned one-off transactions or changes in user behavior. Forecast values are labeled as estimates and never mixed into actual totals.

## Budget alerts

For every budget category in the selected month, the dashboard calculates spending from the owner's expense ledger. Usage at 80% or more is flagged as near-limit; usage above 100% is flagged as exceeded. No alerts are shown for categories below 80%.

## Financial insights and recommendations

The Financial insights page uses the current calendar month from the first day through the current local date. Its comparison is month-to-date against the equivalent elapsed period in the previous month (clamped to that month's last calendar day). Recommendations are deterministic, informational rules based on recorded data; they do not edit transactions, budgets or savings goals.

Monetary totals and category amounts are returned as two-decimal strings and calculated in integer minor units. Percentages are rounded to one decimal place. A zero denominator produces a zero share or no comparison recommendation, as applicable. These figures describe only records entered by the user; missing, delayed or uncategorised records can make the insights incomplete. The service does not infer cash transactions that have not been recorded.

## Data handling

All queries are scoped through the authenticated user's relationships and bounded by the selected month. Aggregates are calculated on demand; no sensitive financial totals are cached.


## Exact dashboard monetary handling

Dashboard monetary aggregates, daily chart source series, category totals and recent-activity amounts remain decimal strings normalized to two places. Budget alert classification compares integer minor units directly: 80% is the near-limit boundary, exactly 100% remains a warning, and values above 100% are exceeded. The chart adapter converts decimal strings to JavaScript numbers only at the final Chart.js JSON serialization boundary; this conversion is display-only and is never reused for server-side calculations or financial decisions.


## Spending checks and anomaly signals

The dashboard may show read-only spending signals for the selected month:

- **Unusual category spend** compares the selected period with the same day-of-month range in each of the previous three calendar months. A category needs recorded spending in at least two comparison months. A signal is shown only when the current amount is at least KES 1,000, at least 50% above the median comparison amount, and at least KES 500 above that median.
- **Possible duplicates** group expenses only when the authenticated user's records share the exact transaction date, category and amount plus the same normalized non-empty tag/note. This is a review prompt, not a determination that a payment is duplicated; repeated payments can be legitimate.

All amount comparisons use integer minor units. Signals disclose the comparison window and available history. No unusual-spend signal is generated for a future month or when its history is insufficient; duplicate checks can still identify matching entries within the selected month. Dismissing a signal stores only its fingerprint in that user's dashboard preferences; it does not modify, merge, delete or recategorise any income or expense record. Dismissal fingerprints are bounded to the latest 100 values.

The checks use only the authenticated user's expense relationship and bounded date ranges. Tags/notes are displayed only within that user's dashboard and are not written to application logs.

## Cash-flow forecast coverage

The dashboard's next-month estimate uses the three calendar months immediately before the selected month. The grouped monthly queries retain both decimal-safe totals and record counts for income, expenses, savings and budgets; net-balance coverage is based on months containing any income, expense or savings records.

A metric is shown only when at least two of the three comparison months contain records for that metric. With 2/3 months, the estimate is labelled limited coverage; with 3/3, it is labelled full coverage. With 0/3 or 1/3, the estimate is withheld and the UI shows the actual coverage instead of displaying a misleading KES 0.00 forecast.

For supported estimates, the arithmetic average still includes all three months, including months with no records as zero. The UI explicitly discloses this treatment. Record presence is only a coverage indicator; it cannot prove that every transaction was captured. The forecast remains a simple baseline with no growth or seasonal adjustment and can be hidden using the existing dashboard forecast preference.