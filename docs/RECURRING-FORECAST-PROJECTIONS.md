# Recurring cash-flow projections

The dashboard displays a separate projection of active recurring income and expense schedules for the same month as the historical-average forecast's target month.

## Projection rules

- Only the authenticated user's schedules with `active = true`, `status = active`, a supported type and a non-null `next_due` are considered.
- Daily schedules project each day from the first due date on or after the projection start.
- Weekly schedules retain the weekday of `next_due` and jump directly to the first matching date on or after the projection start.
- Monthly schedules use `day_of_month` and clamp to the last calendar day when the month is shorter, matching the recurring transaction processor.
- For the current month, the projection starts today; for a future month, it starts on the first day of that month. Already-passed occurrences are excluded.
- At most 500 active schedules are evaluated. If more exist, the UI labels the totals partial and discloses the cap.

## Separation from the historical forecast

Recurring projections are displayed separately and are **not added** to the historical-average estimate. Historical averages may already include recurring payments recorded in prior months; combining the two could double-count them. Projected schedule amounts are not confirmed cash movement.

## Read-only guarantee

The projection service does not call the recurring transaction processor, create income or expense rows, write recurring logs, or advance `next_due`. It only reads active schedule definitions and calculates upcoming dates and integer-minor-unit totals. Overdue occurrences before the projection start are excluded.
