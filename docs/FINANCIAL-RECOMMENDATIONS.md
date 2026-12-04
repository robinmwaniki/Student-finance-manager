# Coverage-aware financial recommendations

The dashboard can show deterministic, rule-based suggestions for the selected month. The feature is independently controlled by the **Show financial recommendations** setting and can be disabled without disabling the historical forecast or spending-anomaly signals.

## Period windows

- For the current month, calculations run from the first day of the month through today.
- For a completed historical month, calculations use the full selected month and the full preceding month for trend comparison.
- For the current month, the comparison window uses the same day-of-month cutoff in the preceding month, clamped to that month's final day. The service returns both comparison dates so the UI and tests can identify the exact window.
- Future months return an unavailable state; recommendations are not projected into periods with no actual records.

## Record coverage and gating

The service records entry counts for income, expenses, savings contributions, previous-period expenses and monthly budgets. It withholds:
- Income-relative and savings-room suggestions when no income entries exist.
- Spending and budget-utilization suggestions when no expense entries exist.
- Month-over-month expense trends when either comparison period has no expense entries.
- Savings-rate suggestions when no savings contributions are recorded.

The coverage note displays the counts and explains which checks were withheld. Entry counts show what is stored in the app; they cannot prove that every real-world transaction was captured. A zero total is not treated as proof that the user had no activity when no entries exist.

## Recommendation rules

Suggestions use fixed thresholds and integer minor-unit comparisons for monetary decisions. The user-facing explanation states the observed values, the comparison window and the rule that triggered the suggestion:

- Recorded expenses at or above 80% of recorded income trigger a budget-room review; spending above recorded income is called out separately.
- Month-over-month expense changes are surfaced only when the absolute change is at least 10%, and the exact comparison dates are returned.
- A category budget enters its review band at 80%; at or above 100% it is marked as reached or exceeded.
- When recorded savings contributions are below 10% of recorded income, and recorded expenses remain below income, an optional target equal to 5% of recorded income is suggested, capped by the remaining recorded income after expenses.

Percentages are presentation values only; all monetary thresholds and target calculations use integer minor units. No machine-learning model, external data provider or automated money movement is involved.

The suggestions are informational and are not an affordability assessment or a guarantee. Users should verify their records and consider essential bills and debt obligations before acting.

## Preference persistence

Dashboard preference updates merge the changed visibility toggles into the existing preference map. This preserves unrelated settings such as dismissed spending-signal fingerprints and future preference keys.
