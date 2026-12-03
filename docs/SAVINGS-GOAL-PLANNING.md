# Savings goal contribution planning

The savings page shows a read-only contribution pace for each goal that has both a positive target amount and a due date.

## Calculation

- Remaining target = max(0, target amount − recorded goal balance).
- Days remaining are inclusive of today and the due date, using the application timezone.
- Daily pace = ceiling(remaining minor units ÷ days remaining).
- 7-day pace = ceiling(remaining minor units ÷ number of 7-day periods remaining).
- 30-day pace = ceiling(remaining minor units ÷ number of 30-day periods remaining).

All calculations use integer minor units through `App\Support\Money`; ceiling division ensures the interval amounts do not understate the remaining target. No floating-point arithmetic is used for the contribution amounts.

## Explicit states

- **Target reached:** remaining amount is zero; no pace is shown.
- **Missing target:** no positive target amount is configured.
- **Missing due date:** the remaining amount is shown, but no pace is invented.
- **Overdue:** the due date has passed and a remaining amount exists; the user can update the due date if the goal is still active.
- **Active:** remaining amount and daily, 7-day and 30-day contribution pace are shown.

## Limitations and safety

These figures are arithmetic schedules only. They do not evaluate income, essential expenses, debt obligations, liquidity or affordability, and they are not a guarantee that the goal will be reached. They do not create recurring contributions, move money, change goal status or modify contribution records. Goal data is loaded through the authenticated user's relationship.
