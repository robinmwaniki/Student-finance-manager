# Coverage-aware financial recommendations

The dashboard can show deterministic, rule-based suggestions for the selected month. The feature is independently controlled by the **Show financial recommendations** setting and can be disabled without disabling the historical forecast or spending-anomaly signals.

## Period windows

- For the current month, calculations run from the first day of the month through today.
- For a completed historical month, calculations use the full selected month and the full preceding month for trend comparison.
- Future months return an unavailable state; recommendations are not projected into periods with no actual records.

## Record coverage and gating

The service records entry counts for income, expenses, savings contributions, previous-period expenses and monthly budgets. It withholds:
- Income-relative and savings-room suggestions when no income entries exist.
- Spending and budget-utilization suggestions when no expense entries exist.
- Month-over-month expense trends when either comparison period has no expense entries.
- Savings-rate suggestions when no savings contributions are recorded.

The coverage note displays the counts and explains which checks were withheld. Entry counts show what is stored in the app; they cannot prove that every real-world transaction was captured. A zero total is not treated as proof that the user had no activity when no entries exist.

## Recommendation rules

Suggestions use fixed thresholds and integer minor-unit comparisons for monetary decisions. They explain the observed records and the rule that triggered the suggestion. Percentages are presentation values only. No machine-learning model, external data provider or automated money movement is involved.

The suggestions are informational and are not an affordability assessment or a guarantee. Users should verify their records and consider essential bills and debt obligations before acting.

## Preference persistence

Dashboard preference updates merge the changed visibility toggles into the existing preference map. This preserves unrelated settings such as dismissed spending-signal fingerprints and future preference keys.
